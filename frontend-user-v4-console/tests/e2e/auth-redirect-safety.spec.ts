import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 登录回跳安全回归：合法站内路径（含嵌套查询/支付回跳）原样保留，
 * 协议相对、反斜杠、编码绕过与控制字符回退到控制台首页。
 */
const EMAIL = 'auth-e2e@example.invalid';
const PASSWORD = 'Mock-Password!';
const USER = {
  id: 101,
  name: '模拟用户',
  nickname: '模拟用户',
  email: EMAIL,
  phone: '19900000000',
  cash_balance: '0.00',
};
const SESSION = {
  action: 'login',
  user_id: USER.id,
  token: 'mock-auth-redirect-token',
  user: USER,
  requires_2fa: false,
  challenge_token: '',
};

test.use({ serviceWorkers: 'block' });

async function mockApi(page: Page) {
  await page.route(
    (url) => url.pathname.startsWith('/api/'),
    async (route: Route) => {
      const request = route.request();
      const pathname = new URL(request.url()).pathname;
      const method = request.method();
      const headers = { 'access-control-allow-origin': '*' };
      const ok = (data: unknown) => route.fulfill({ headers, json: { code: 0, data } });

      if (method === 'OPTIONS') {
        return route.fulfill({
          status: 204,
          headers: {
            ...headers,
            'access-control-allow-methods': 'GET, POST, OPTIONS',
            'access-control-allow-headers': request.headers()['access-control-request-headers'] ?? '',
          },
        });
      }

      if (pathname === '/api/v2/client/auth/captcha-config') {
        return ok({ enabled: false, captcha_id: '', scenes: {} });
      }
      if (pathname === '/api/v2/client/auth/info') {
        return ok(USER);
      }
      if (pathname === '/api/v2/client/auth/social/providers') {
        return ok({ providers: [], auto_register: false });
      }
      if (pathname === '/api/v2/client/auth/social/oauth/providers') {
        return ok({ list: [] });
      }
      if (pathname === '/api/v2/site/config') {
        return ok({ site_name: '认证回归测试站', product_display_mode: 'card' });
      }
      if (pathname === '/api/v2/client/login') {
        return ok(SESSION);
      }

      return method === 'GET' || method === 'HEAD' ? ok({ list: [], total: 0 }) : route.abort();
    },
  );
}

async function seedClientSession(page: Page, token: string | null) {
  await page.addInitScript((value: string | null) => {
    if (value) window.localStorage.setItem('client_token', value);
  }, token);
}

test.describe('登录回跳安全', () => {
  test('密码登录成功后保留合法回跳及嵌套查询参数', async ({ page }) => {
    await mockApi(page);
    const redirect = '/client/payments?order_id=123&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall';
    await page.goto(`/client/login?redirect=${encodeURIComponent(redirect)}`);

    const form = page.locator('.auth-shell .client-auth-form').first();
    await form.locator('#login-account').locator('input').fill(EMAIL);
    await form.locator('#login-password').locator('input').fill(PASSWORD);
    await form.getByRole('button', { name: '登录', exact: true }).click();

    await expect(page).toHaveURL(
      (url) =>
        url.pathname === '/client/payments' &&
        url.searchParams.get('order_id') === '123' &&
        url.searchParams.get('next') === '/client/orders?page=2&tab=all',
      { timeout: 10000 },
    );
  });

  // 已登录访客访问登录页时走 permission.ts 的 guest 回跳，复用同一个 helper
  test('已登录访客只按安全站内回跳落地，危险回跳统一回退首页', async ({ page }) => {
    await mockApi(page);
    await seedClientSession(page, 'mock-guest-token');

    const validTarget = '/client/invoices?status=unpaid&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall';
    await page.goto(`/client/login?redirect=${encodeURIComponent(validTarget)}`);
    await expect(page).toHaveURL(
      (url) =>
        url.pathname === '/client/invoices' &&
        url.searchParams.get('status') === 'unpaid' &&
        url.searchParams.get('next') === '/client/orders?page=2&tab=all',
      { timeout: 10000 },
    );

    for (const unsafe of [
      '//evil.com',
      '/\\evil.com',
      '/client/\\evil.com',
      '/%2F%2Fevil.com',
      '/%5Cevil.com',
      'https://evil.com/client',
      '/client/profile\n',
    ]) {
      await page.goto(`/client/login?redirect=${encodeURIComponent(unsafe)}`);
      await expect(page).toHaveURL((url) => url.pathname === '/client/dashboard', { timeout: 10000 });
    }
  });

  test('注册与找回密码链接透传合法回跳并丢弃危险回跳', async ({ page }) => {
    await mockApi(page);
    const redirect = '/client/payments?order_id=7&next=%2Fclient%2Forders%3Fpage%3D2%26tab%3Dall';
    await page.goto(`/client/login?redirect=${encodeURIComponent(redirect)}`);

    const registerLink = page.locator('a[href*="/client/register"]');
    const forgotLink = page.locator('a[href*="/client/forgot-password"]');
    await expect(registerLink).toHaveCount(1);
    await expect(forgotLink).toHaveCount(1);

    const readRedirect = async (href: string | null) => {
      const url = new URL(href ?? '', 'http://127.0.0.1:5177');
      return { hasRedirect: url.searchParams.has('redirect'), redirect: url.searchParams.get('redirect') };
    };

    expect(await readRedirect(await registerLink.getAttribute('href'))).toEqual({
      hasRedirect: true,
      redirect,
    });
    expect(await readRedirect(await forgotLink.getAttribute('href'))).toEqual({
      hasRedirect: true,
      redirect,
    });

    await page.goto(`/client/login?redirect=${encodeURIComponent('//evil.com')}`);
    await expect(registerLink).toHaveCount(1);
    await expect(forgotLink).toHaveCount(1);
    expect((await readRedirect(await registerLink.getAttribute('href'))).hasRedirect).toBe(false);
    expect((await readRedirect(await forgotLink.getAttribute('href'))).hasRedirect).toBe(false);
  });
});
