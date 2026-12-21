import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 控制台个人中心的版式（个人资料页改版）。
 *
 * 锁住三件事：
 *  1. 宽屏两列：左表单 / 右账号概览卡（概览在右侧，不压在主栏上）；
 *  2. 窄屏收成一列：概览卡落到表单下方，不再吸顶；
 *  3. 身份类信息只出现一次：账号 ID / 注册时间 / 余额 在概览卡里，表单只留有可编辑项。
 */

const PROFILE_INFO = {
  id: 1024,
  email: 'user@example.com',
  nickname: '测试用户',
  phone: '13300000000',
  qq: '10001',
  cash_balance: '128.50',
  created_at: '2026-01-10T09:00:00+08:00',
  last_login_at: '2026-12-20T21:05:00+08:00',
  last_login_ip: '203.0.113.7',
  avatar: 'https://q1.qlogo.cn/g?b=qq&nk=10001&s=100',
  member_level: { id: 2, name: '黄金会员', code: 'gold', reward_rate: '5.00' },
  is_verified: 1,
  real_name: '张三',
  id_card_masked: '110***********0011',
  agent_group: { id: 3, name: '金牌代理' },
};

async function seedClientSession(page: Page): Promise<void> {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'profile-e2e-token');
  });
}

async function mockClientApi(page: Page, infoOverrides: Partial<typeof PROFILE_INFO> = {}): Promise<void> {
  await page.route('**/api/v2/site/**', async (route: Route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok({ ...PROFILE_INFO, ...infoOverrides });
    if (pathname.endsWith('/auth/passkey')) return ok({ items: [] });
    if (pathname.endsWith('/auth/2fa/status')) return ok({ enabled: false });
    if (pathname.endsWith('/auth/notification-preferences')) return ok({ items: [] });

    return ok({});
  });
}

test.describe('控制台个人中心版式', () => {
  test('宽屏两列：概览卡在表单右侧', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page);
    await page.setViewportSize({ width: 1440, height: 960 });
    await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });

    const main = page.locator('.profile-main');
    const aside = page.locator('.account-summary');
    await expect(aside).toBeVisible();

    const mainBox = await main.boundingBox();
    const asideBox = await aside.boundingBox();
    expect(asideBox?.x ?? 0).toBeGreaterThan((mainBox?.x ?? 0) + (mainBox?.width ?? 0) - 1);
  });

  test('窄屏单列：概览卡落到表单下方', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });

    const mainBox = await page.locator('.profile-main').boundingBox();
    const asideBox = await page.locator('.account-summary').boundingBox();
    expect(asideBox?.y ?? 0).toBeGreaterThan((mainBox?.y ?? 0) + (mainBox?.height ?? 0) - 1);
  });

  test('概览卡承载身份信息，表单只留可编辑项', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page);
    await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });

    const aside = page.locator('.account-summary');
    await expect(aside.getByText('测试用户')).toBeVisible();
    await expect(aside.getByText('已注册')).toBeVisible();
    await page.waitForTimeout(700);
    await expect(aside.getByText('1024')).toBeVisible();
    await expect(aside.getByText('¥128.50')).toBeVisible();
    await expect(aside.getByText('金牌代理')).toBeVisible();
    // 登录记录与会员等级也在概览卡里（数据来自 /auth/info 的 last_login_* / member_level）
    await expect(aside.getByText('最近登录')).toBeVisible();
    // 时间按浏览器本地时区格式化，CI 跑在 UTC，所以断言格式而不是具体钟点
    await expect(aside.locator('li', { hasText: '最近登录' }).locator('.account-summary__value')).toHaveText(
      /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/,
    );
    await expect(aside.getByText('203.0.113.7')).toBeVisible();
    await expect(aside.getByText('黄金会员')).toBeVisible();

    // 表单里仍然是可编辑的昵称 / QQ，且不再重复展示账号 ID 与余额
    const form = page.locator('.profile-form');
    await expect(form).toBeVisible();
    await expect(form.getByText('登录邮箱')).toBeVisible();
    await expect(form.locator('input[value="1024"]')).toHaveCount(0);
  });

  test('从未登录过时概览卡给明确文案而不是空白', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page, { last_login_at: '', last_login_ip: '', avatar: '' });
    await page.goto('/client/profile', { waitUntil: 'domcontentloaded' });

    const aside = page.locator('.account-summary');
    await expect(aside.getByText('还没有登录记录')).toBeVisible();
    // 没有 QQ 头像时退回昵称首字母占位
    await expect(aside.locator('.t-avatar').first()).toContainText('测');
  });

  test('账户安全页：概览卡给出安全项目完成度与待办项', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page);
    await page.goto('/client/security', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.account-summary').getByText('安全项目')).toBeVisible();
    await page.waitForTimeout(600);

    const aside = page.locator('.account-summary');
    await expect(aside.getByText('安全项目')).toBeVisible();
    // 概览卡在安全页也存在（三处分区共用同一列）
    await expect(aside.getByText('测试用户')).toBeVisible();

    // 已开启项 / 总项数，与左侧列表同源
    const ratio = await aside.locator('.account-summary__section-count').textContent();
    expect(ratio).toMatch(/\d+\/\d+/);

    // 左侧每一条都读得出「是否开启」，右侧待办提示来自同一份数据
    await expect(page.locator('.security-list')).toBeVisible();
    await expect(aside.locator('.account-summary__section-hint')).toBeVisible();
  });

  test('消息提醒页：概览卡给出已开启的提醒项数量', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page);
    await page.goto('/client/notification', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.account-summary').getByText('提醒设置')).toBeVisible();
    await page.waitForTimeout(600);

    const aside = page.locator('.account-summary');
    await expect(aside.getByText('提醒设置')).toBeVisible();
    await expect(aside.getByText(/记得在左侧点「保存设置」/)).toBeVisible();
    const ratio = await aside.locator('.account-summary__section-count').textContent();
    expect(ratio).toMatch(/\d+\/\d+/);
  });
});
