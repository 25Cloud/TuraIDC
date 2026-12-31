import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, USER_INFO } from './helpers/serviceList';

async function openSecurity(page: Page, account = { ...USER_INFO, real_name: '示例用户' }) {
  await mockServicesApi(page);
  const writes: { path: string; body: Record<string, unknown> }[] = [];
  await page.route('**/api/v2/site/**', (route) => route.fulfill({ json: { code: 0, data: {} } }));
  await page.route('**/api/v2/client/auth/**', (route) => {
    const req = route.request();
    const path = new URL(req.url()).pathname.split('/').pop()!;
    if (req.method() !== 'GET') writes.push({ path, body: req.postData() ? req.postDataJSON() : {} });
    return route.fulfill({ json: { code: 0, data: path === 'info' ? account : {} } });
  });
  await page.goto('/client/security', { waitUntil: 'domcontentloaded' });
  const panel = page.getByRole('region', { name: '账号保护' });
  await expect(panel.getByRole('button', { name: '修改密码' })).toBeEnabled();
  return { panel, writes };
}

test('账户安全的项目、状态和操作分列展示，实名入口可用', async ({ page }, testInfo) => {
  const { panel, writes } = await openSecurity(page);
  const table = panel.getByRole('table', { name: '账号保护' });
  await expect(table.getByRole('columnheader')).toHaveText(['安全项', '状态', '操作']);
  await expect(table.getByRole('rowheader').locator('strong')).toHaveText([
    '实名认证',
    '安全手机',
    '安全邮箱',
    '登录密码',
  ]);
  await expect(table.locator('.security-status')).toHaveText(['已完成', '已绑定', '已绑定', '已设置']);
  await expect(table.getByRole('button')).toHaveText(['查看认证', '更换绑定', '更换绑定', '修改密码']);
  await expect(table.locator('tbody svg')).toHaveCount(4);
  await expect(table.locator('tbody strong').first()).toHaveCSS('font-size', '14px');
  const rows = await table
    .locator('tr')
    .evaluateAll((els) => els.map((el) => Math.round(el.getBoundingClientRect().height)));
  expect(rows).toEqual([40, 71, 71, 71, 71]);
  await page.screenshot({ path: testInfo.outputPath('账户安全.png') });
  const verify = table.getByRole('button', { name: '查看认证' });
  await verify.hover();
  await expect(verify).toHaveCSS('text-decoration-line', 'underline');
  await verify.press('Enter');
  await expect(page).toHaveURL(/\/client\/verification$/);
  expect(writes).toEqual([]);
});

test('长联系方式和密码弹窗在窄屏可用，取消后清空原密码', async ({ page }, testInfo) => {
  const { panel, writes } = await openSecurity(page, {
    ...USER_INFO,
    real_name: '',
    is_verified: 0,
    phone: '',
    email: `${'example'.repeat(9)}@example.invalid`,
  });
  await expect(panel.locator('.security-status')).toHaveText(['待处理', '未绑定', '已绑定', '已设置']);
  for (const width of [1440, 1224, 980, 768, 390, 320]) {
    await page.setViewportSize({ width, height: 850 });
    await expect
      .poll(() =>
        page.evaluate(() =>
          Array.from(
            document.querySelectorAll(
              'html, .security-panel, .security-list, .security-item, .security-item th, .security-item td',
            ),
          ).every((el) => el.scrollWidth <= el.clientWidth + 1),
        ),
      )
      .toBe(true);
  }
  const modify = panel.getByRole('button', { name: '修改密码' });
  await expect(modify).toHaveCSS('height', '44px');
  await page.screenshot({ path: testInfo.outputPath('账户安全手机.png') });
  await modify.click();
  const dialog = page.getByRole('dialog', { name: '修改登录密码' });
  await dialog.getByLabel('原密码', { exact: true }).fill('temporary-input');
  await dialog.getByRole('button', { name: '取消' }).click();
  await expect(dialog).toBeHidden();
  await modify.click();
  await expect(dialog.getByLabel('原密码', { exact: true })).toHaveValue('');
  await dialog.getByRole('button', { name: '忘记原密码' }).click();
  const reset = page.getByRole('dialog', { name: '验证码重置密码' });
  await expect(reset.getByLabel('验证对象')).toHaveValue(`${'example'.repeat(9)}@example.invalid`);
  await expect(reset.locator('.bind-code-row input')).toBeEditable();
  await reset.getByRole('button', { name: '取消' }).click();
  expect(writes).toEqual([]);
});

test('重置密码区分手机和邮箱的验证码与倒计时，提交后回到登录页', async ({ page }) => {
  const { panel, writes } = await openSecurity(page);
  await panel.getByRole('button', { name: '修改密码' }).click();
  await page.getByRole('button', { name: '忘记原密码' }).click();
  const reset = page.getByRole('dialog', { name: '验证码重置密码' });
  const send = reset.locator('.bind-code-row button');
  const code = reset.getByLabel('验证码', { exact: true });
  await expect(reset.getByLabel('验证对象')).toHaveValue(USER_INFO.phone);
  await send.click();
  await expect(send).toHaveText(/^\d+s$/);
  await code.fill('123456');
  await reset.getByText('邮箱验证', { exact: true }).click();
  await expect(code).toHaveValue('');
  await expect(reset.getByLabel('验证对象')).toHaveValue(USER_INFO.email);
  await expect(send).toBeEnabled();
  await send.click();
  await expect(send).toHaveText(/^\d+s$/);
  await reset.getByText('手机验证', { exact: true }).click();
  await expect(send).toBeDisabled();
  await reset.getByText('邮箱验证', { exact: true }).click();
  await code.fill('654321');
  const password = crypto.randomUUID();
  await reset.getByLabel('新密码', { exact: true }).fill(password);
  await reset.getByLabel('确认密码', { exact: true }).fill(password);
  await reset.getByRole('button', { name: '确定', exact: true }).click();
  await expect(page).toHaveURL(/\/client\/login/);
  expect(writes.map((item) => item.path)).toEqual(['phone-code', 'email-code', 'reset-password', 'logout']);
  expect(writes[0].body).toMatchObject({ phone: USER_INFO.phone, purpose: 'reset_password' });
  expect(writes[1].body).toMatchObject({ email: USER_INFO.email });
  expect(writes[2].body).toEqual({
    account: USER_INFO.email,
    code: '654321',
    password,
    password_confirmation: password,
  });
});

test('没有绑定联系方式时仍可用原密码修改，不提供空的验证码目标', async ({ page }) => {
  const { panel, writes } = await openSecurity(page, { ...USER_INFO, real_name: '', phone: '', email: '' });
  await panel.getByRole('button', { name: '修改密码' }).click();
  const dialog = page.getByRole('dialog', { name: '修改登录密码' });
  await expect(dialog.getByLabel('原密码', { exact: true })).toBeEditable();
  await expect(dialog.getByRole('button', { name: '忘记原密码' })).toHaveCount(0);
  await dialog.getByRole('button', { name: '取消' }).click();
  expect(writes).toEqual([]);
});
