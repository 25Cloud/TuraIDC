import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, USER_INFO } from './helpers/serviceList';

const sample = {
  ...USER_INFO,
  id: 71005,
  nickname: '晴天',
  qq: '234567890',
  created_at: '2026-12-01 12:20:12',
  cash_balance: '18.50',
  agent_group: { id: 7, name: '示例分组' },
};

async function prepare(page: Page, overrides: Partial<typeof sample> = {}) {
  const account = { ...sample, ...overrides };
  const updates: Record<string, unknown>[] = [];
  await mockServicesApi(page);
  await page.addInitScript(() => {
    let copied = '';
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        writeText: async (text: string) => {
          copied = text;
        },
        readText: async () => copied,
      },
    });
  });
  await page.route('**/api/v2/site/**', (route) => route.fulfill({ json: { code: 0, data: {} } }));
  await page.route('**/api/v2/client/auth/info', (route) => route.fulfill({ json: { code: 0, data: account } }));
  await page.route('**/api/v2/client/auth/profile', (route) => {
    expect(route.request().method()).toBe('PUT');
    const body = route.request().postDataJSON();
    updates.push(body);
    Object.assign(account, body);
    return route.fulfill({ json: { code: 0, data: { nickname: account.nickname, qq: account.qq } } });
  });
  await page.goto('/client/profile');
  const panels = page.locator('.profile-panels');
  await expect(panels.getByText(String(account.id), { exact: true })).toBeVisible();
  return { panels, updates };
}

test('个人资料只读展示，复制账户 ID，余额显隐跨刷新保留，分区入口独立', async ({ page }, testInfo) => {
  const { panels, updates } = await prepare(page);
  const info = panels.getByRole('region', { name: '基本信息' });
  await expect(panels.getByRole('textbox')).toHaveCount(0);
  await expect(info).toContainText(sample.created_at);
  await expect(info).toContainText(sample.agent_group.name);
  await expect(info).toContainText('已实名');
  await expect(info.getByRole('link', { name: '查看认证' })).toHaveAttribute('href', '/client/verification');
  await expect(info.getByRole('link', { name: '账户充值' })).toHaveAttribute('href', '/client/recharge');
  await expect(info.locator('.profile-avatar')).toHaveCSS('width', '64px');
  await expect(info.getByRole('heading')).toHaveCSS('font-size', '14px');
  await info.getByRole('button', { name: '复制账户ID' }).click();
  await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe('71005');
  await info.getByRole('button', { name: '隐藏余额' }).click();
  await page.reload();
  await expect(info.getByRole('button', { name: '显示余额' })).toBeVisible();
  await expect(info).not.toContainText('18.50');
  await info.getByRole('button', { name: '显示余额' }).click();
  await expect(info).toContainText('¥18.50');
  await page.screenshot({ path: testInfo.outputPath('个人资料.png') });

  await panels.getByRole('button', { name: '更换绑定邮箱' }).click();
  const dialog = page.getByRole('dialog', { name: '更换绑定邮箱' });
  await expect(dialog.getByLabel('原邮箱', { exact: true })).toHaveValue(sample.email);
  await dialog.getByRole('button', { name: '取消' }).click();
  await panels.getByRole('link', { name: '账户安全' }).click();
  await expect(page).toHaveURL(/\/client\/security$/);
  await expect(page.locator('.security-list')).toBeVisible();
  await expect(panels).toHaveCount(0);
  await page.locator('.arco-menu-item', { hasText: '消息提醒' }).click();
  await expect(page.locator('.notification-list')).toBeVisible();
  await expect(panels).toHaveCount(0);
  expect(updates).toEqual([]);
});

test('首次刷新资料时暂缓编辑，避免保存 QQ 时带上缓存中的旧昵称', async ({ page }) => {
  await mockServicesApi(page);
  await page.route('**/api/v2/site/**', (route) => route.fulfill({ json: { code: 0, data: {} } }));
  let release!: () => void;
  const ready = new Promise<void>((resolve) => {
    release = resolve;
  });
  let first = true;
  await page.route('**/api/v2/client/auth/info', async (route) => {
    if (first) {
      first = false;
      return route.fulfill({ json: { code: 0, data: sample } });
    }
    await ready;
    return route.fulfill({ json: { code: 0, data: { ...sample, nickname: '最新昵称' } } });
  });
  await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });
  const panels = page.locator('.profile-panels');
  const qq = panels.getByRole('button', { name: '编辑QQ 号' });
  try {
    await expect(panels.getByText(sample.nickname, { exact: true })).toBeVisible();
    await expect(qq).toBeDisabled();
  } finally {
    release();
  }
  await expect(panels.getByText('最新昵称', { exact: true })).toBeVisible();
  await expect(qq).toBeEnabled();
});

test('昵称与 QQ 各自保存，未提交的草稿不会串入其他字段', async ({ page }) => {
  const { panels, updates } = await prepare(page);
  const editName = panels.getByRole('button', { name: '编辑账号昵称' });
  const editQq = panels.getByRole('button', { name: '编辑QQ 号' });
  await editName.click();
  const name = panels.getByRole('textbox', { name: '账号昵称' });
  await expect(name).toBeFocused();
  await expect(panels.locator('.field-editor')).toHaveCSS('height', '32px');
  await expect(panels.locator('.field-editor .arco-input-wrapper')).toHaveCSS('width', '200px');
  await name.fill('   ');
  await name.press('Enter');
  await expect(page.getByText('账号昵称不能为空')).toBeVisible();
  await name.fill('  新昵称  ');
  await editQq.click();
  const qq = panels.getByRole('textbox', { name: 'QQ 号' });
  await qq.fill('1234');
  await qq.press('Enter');
  await expect(page.getByText('QQ 号需为 5-20 位数字')).toBeVisible();
  expect(updates).toEqual([]);

  await qq.fill('987654321');
  await name.press('Enter');
  await expect(editName).toBeFocused();
  await expect(panels.getByText('新昵称', { exact: true })).toBeVisible();
  await expect(qq).toHaveValue('987654321');
  expect(updates).toEqual([{ nickname: '新昵称' }]);
  await panels.getByRole('button', { name: '保存资料' }).click();
  await expect(panels.getByText('987654321', { exact: true })).toBeVisible();
  expect(updates[1]).toEqual({ nickname: '新昵称', qq: '987654321' });

  await editName.click();
  await name.fill('放弃修改');
  await name.press('Escape');
  await expect(editName).toBeFocused();
  await expect(panels.getByText('新昵称', { exact: true })).toBeVisible();
  await editQq.click();
  await qq.fill('');
  await qq.press('Enter');
  await expect(editQq).toBeVisible();
  expect(updates[2]).toEqual({ nickname: '新昵称', qq: '' });
  expect(updates).toHaveLength(3);
});

test('窄屏长资料换行，手机触控可编辑和取消，未认证及未绑定时显示相应入口', async ({ page }, testInfo) => {
  await page.setViewportSize({ width: 320, height: 844 });
  const { panels, updates } = await prepare(page, {
    nickname: 'Example'.repeat(7),
    phone: '',
    is_verified: 0,
    email: `${'example'.repeat(9)}@example.invalid`,
    agent_group: { id: 2, name: 'ExampleGroup'.repeat(6) },
  });
  await expect(panels.getByRole('link', { name: '立即认证' })).toHaveAttribute('href', '/client/verification');
  const edit = panels.getByRole('button', { name: '编辑QQ 号' });
  await expect(edit).toHaveCSS('height', '44px');
  await edit.click();
  await panels.getByRole('textbox', { name: 'QQ 号' }).fill('7654321');
  await page.screenshot({ path: testInfo.outputPath('个人资料手机编辑.png') });
  for (const width of [320, 390, 768, 980, 1224, 1440]) {
    await page.setViewportSize({ width, height: 844 });
    await expect
      .poll(() =>
        page.evaluate(() =>
          Array.from(
            document.querySelectorAll(
              'html,.turaidc-console-arco-layout,.profile-panel,.basic-grid,.profile-fields,.profile-fields dd,.field-editor',
            ),
          ).every((el) => el.scrollWidth <= el.clientWidth + 1),
        ),
      )
      .toBe(true);
  }
  await panels.getByRole('button', { name: '取消' }).click();
  await expect(panels.getByText(sample.qq, { exact: true })).toBeVisible();
  await panels.getByRole('button', { name: '绑定手机号' }).click();
  await expect(page.getByRole('dialog', { name: '绑定手机号' })).toBeVisible();
  expect(updates).toEqual([]);
});
