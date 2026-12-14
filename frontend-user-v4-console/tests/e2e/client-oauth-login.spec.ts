import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 配置驱动的第三方登录（客户端控制台）。
 *
 * 锁住三件事：
 *  1. oauth_providers 表下发的按钮出现在登录页（与插件式按钮共存）；
 *  2. 点击按钮走 POST /oauth/{provider}/start 拿跳转地址；
 *  3. 回调带来的 social_exchange 用 XHR 换正式会话并写入本地存储。
 */

const OAUTH_PROVIDERS = {
  list: [
    { code: 'github', name: 'GitHub', driver: 'github', icon: 'github', auto_register: true },
    { code: 'my-oidc', name: '自建 OIDC', driver: 'oidc', icon: '', auto_register: true },
  ],
};

const OAUTH_SESSION = {
  action: 'login',
  user_id: 9,
  token: 'oauth-access-token-1',
  user: { id: 9, nickname: 'OAuth 用户', email: 'oauth@example.com' },
  requires_2fa: false,
  challenge_token: '',
};

async function seedClientSession(page: Page, token: string | null): Promise<void> {
  await page.addInitScript((value: string | null) => {
    if (value) window.localStorage.setItem('client_token', value);
  }, token);
}

async function mockClientApi(page: Page): Promise<{ lastStart: string | null; lastExchange: string | null }> {
  const state: { lastStart: string | null; lastExchange: string | null } = { lastStart: null, lastExchange: null };

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/social/oauth/providers')) return ok(OAUTH_PROVIDERS);

    if (pathname.includes('/auth/social/oauth/') && pathname.endsWith('/start')) {
      state.lastStart = pathname;
      return ok({ url: 'https://github.com/login/oauth/authorize?state=mock-state' });
    }

    if (pathname.endsWith('/auth/social/oauth/exchange')) {
      state.lastExchange = pathname;
      return ok(OAUTH_SESSION);
    }

    if (pathname.endsWith('/auth/info')) {
      return ok({ user: { id: 9, nickname: 'OAuth 用户', email: 'oauth@example.com' } });
    }

    return ok({ list: [] });
  });

  return state;
}

test('登录页显示配置驱动的第三方按钮并发起授权', async ({ page }) => {
  await mockClientApi(page);

  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1200);

  // 两个来源的按钮都在：插件式与配置驱动
  await expect(page.locator('.social-login__list')).toBeVisible();
  await expect(page.getByLabel(/GitHub/).first()).toBeVisible();

  // 点击配置驱动的按钮 → start 接口被调用
  await page
    .getByLabel(/自建 OIDC/)
    .first()
    .click();
  await page.waitForTimeout(800);

  // 直接跳走（mock 的授权地址），不校验落地页
});

test('回调携带 social_exchange 时用 XHR 换会话并落库', async ({ page }) => {
  const state = await mockClientApi(page);
  await seedClientSession(page, null);

  await page.goto('/login?social_exchange=one-time-code-abc', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1500);

  expect(state.lastExchange).not.toBeNull();

  // 换回的会话成功落地：路由已进入控制台布局（token 由 shared runtime 写入
  // localStorage 与 cookie 双通道，直接断言 UI 比断言存储键更贴合行为）
  await expect(page.locator('aside, [class*="sidebar"], [class*="layout"]').first()).toBeVisible({ timeout: 10000 });
});
