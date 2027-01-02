import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 魔方财务对接（上游 API）凭据状态回归。
 *
 * 只基于后端现有字段 enabled / username / has_password / is_expired / login_url：
 * - enabled 但缺密码或用户名：凭据不完整警示，仍可重置密码 / 保存策略；
 * - is_expired：过期警示，不再是绿色正常态；
 * - login_url 缺失或不是合法 http(s) 登录地址：加载失败错误态，不渲染空地址/复制/开启按钮。
 */

const USER_INFO = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '0.00',
  is_verified: 0,
  created_at: '2026-08-20 10:00:00',
};

const BASE_STATUS = {
  enabled: true,
  username: 'zjmf_1_abc123',
  has_password: true,
  login_url: 'https://console.example.test/api/v2/zjmf/zjmf_api_login',
  ip_allowlist: ['203.0.113.0/24'],
  expires_at: '2026-12-31 00:00:00',
  is_expired: false,
  last_used_at: '2026-09-16 10:00:00',
};

async function mockUpstream(page: Page, initialStatus: Record<string, unknown>) {
  let upstreamStatus: Record<string, unknown> = { ...initialStatus };
  let resetRequests = 0;

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'api-upstream-status-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return respond(USER_INFO);
    if (url.pathname.endsWith('/auth/notification-preferences')) return respond({});
    if (url.pathname.endsWith('/upstream-api') && method === 'GET') return respond(upstreamStatus);
    if (url.pathname.endsWith('/upstream-api/reset-password') && method === 'POST') {
      resetRequests += 1;
      // 重置成功后后端会写入新密码：后续状态查询返回 has_password=true
      upstreamStatus = { ...upstreamStatus, has_password: true };
      return respond({
        username: upstreamStatus.username,
        password: 'ResetPassw0rd!2027',
        login_url: upstreamStatus.login_url,
      });
    }
    if (url.pathname.endsWith('/api-keys') && method === 'GET') return respond({ list: [] });

    return respond({});
  });

  return {
    setStatus: (status: Record<string, unknown>) => {
      upstreamStatus = { ...status };
    },
    getResetRequests: () => resetRequests,
  };
}

async function openUpstream(page: Page) {
  await page.goto('/client/api-keys?tab=upstream', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.api-key-hero__title')).toHaveText('API 凭据');
}

test.describe('魔方财务对接 · 上游凭据状态', () => {
  test('凭据完整且未过期时显示绿色已开启状态', async ({ page }) => {
    await mockUpstream(page, BASE_STATUS);
    await openUpstream(page);

    const state = page.locator('.upstream-panel .upstream-state');
    await expect(state).toBeVisible();
    await expect(state).toHaveClass(/t-alert--success/);
    await expect(state.locator('.t-alert__title')).toHaveText('上游 API 已开启');
    await expect(state).toContainText('凭据完整且未过期');
  });

  test('enabled 但未设置密码时显示凭据不完整警示，并可重置密码恢复', async ({ page }) => {
    const mock = await mockUpstream(page, { ...BASE_STATUS, has_password: false });
    await openUpstream(page);

    const panel = page.locator('.upstream-panel');
    await expect(panel).toBeVisible();
    const state = panel.locator('.upstream-state');
    await expect(state).toBeVisible();
    await expect(state).toHaveClass(/t-alert--warning/);
    await expect(state).not.toHaveClass(/t-alert--success/);
    await expect(state.locator('.t-alert__title')).toHaveText('上游 API 已开启，但凭据不完整');
    await expect(state).toContainText('凭据缺少 API 用户名或密码');
    await expect(page.locator('.upstream-state.t-alert--success')).toHaveCount(0);
    await expect(panel.locator('.t-form__item', { hasText: 'API 密码' })).toContainText('未设置');

    // 仍提供可操作按钮，且不再出现「开启上游 API」的乐观入口
    await expect(panel.getByRole('button', { name: '重置密码' })).toBeEnabled();
    await expect(panel.getByRole('button', { name: '保存安全策略' })).toBeEnabled();
    await expect(panel.getByRole('button', { name: '开启上游 API' })).toHaveCount(0);

    await panel.getByRole('button', { name: '重置密码' }).click();
    await expect.poll(() => mock.getResetRequests()).toBe(1);
    const credentialDialog = page.locator('.t-dialog', { hasText: '新的上游 API 密码' });
    await expect(credentialDialog).toBeVisible();
    await expect(credentialDialog).toContainText('ResetPassw0rd!2027');
    // 密码补全后重新拉取状态，提示恢复绿色正常态
    await expect(page.locator('.upstream-state')).toHaveClass(/t-alert--success/);
  });

  test('is_expired=true 时显示过期警示，仍可重置密码与保存策略', async ({ page }) => {
    await mockUpstream(page, { ...BASE_STATUS, is_expired: true });
    await openUpstream(page);

    const panel = page.locator('.upstream-panel');
    await expect(panel).toBeVisible();
    const state = panel.locator('.upstream-state');
    await expect(state).toBeVisible();
    await expect(state).toHaveClass(/t-alert--error/);
    await expect(state).not.toHaveClass(/t-alert--success/);
    await expect(state.locator('.t-alert__title')).toHaveText('上游 API 凭据已过期');
    await expect(state).toContainText('该凭据已过期，智简魔方财务侧无法再换取 JWT，请更新有效期。');
    await expect(page.locator('.upstream-state.t-alert--success')).toHaveCount(0);
    await expect(panel.getByRole('button', { name: '重置密码' })).toBeEnabled();
    await expect(panel.getByRole('button', { name: '保存安全策略' })).toBeEnabled();
  });

  test('login_url 缺失或非法时进入错误态，不显示空地址/开启按钮且重试可恢复', async ({ page }) => {
    const mock = await mockUpstream(page, {
      ...BASE_STATUS,
      enabled: false,
      has_password: false,
      login_url: '',
    });
    await openUpstream(page);

    const error = page.locator('.data-state__error');
    await expect(error).toBeVisible();
    await expect(error).toContainText('加载失败');
    await expect(error).toContainText('上游 API 登录地址无效，无法确定接入地址，请稍后重试或联系管理员。');
    await expect(page.locator('.upstream-panel')).toHaveCount(0);
    await expect(page.locator('.upstream-state')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '开启上游 API' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: '复制' })).toHaveCount(0);

    const retry = error.getByRole('button', { name: '重新加载' });
    await expect(retry).toBeVisible();

    // 非 http(s) 地址同样视为失败，不能展示可复制地址
    mock.setStatus({ ...BASE_STATUS, enabled: false, has_password: false, login_url: 'not-a-url' });
    await retry.click();
    await expect(error).toBeVisible();
    await expect(error).toContainText('上游 API 登录地址无效');
    await expect(page.locator('.upstream-panel')).toHaveCount(0);

    // 恢复合法 login_url 后可正常加载
    mock.setStatus({ ...BASE_STATUS, enabled: false, has_password: false, is_expired: false });
    await retry.click();
    await expect(page.locator('.upstream-panel')).toBeVisible();
    const state = page.locator('.upstream-state');
    await expect(state).toHaveClass(/t-alert--info/);
    await expect(state.locator('.t-alert__title')).toHaveText('上游 API 尚未开启');
    await expect(page.getByRole('button', { name: '开启上游 API' })).toBeEnabled();
  });
});
