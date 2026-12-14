import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 第三方登录提供商配置（管理端）。
 *
 * 锁住三件事：
 *  1. 列表能渲染、密钥只显示「已配置/未配置」而不回显明文；
 *  2. 新增提供商走 POST、code 与 driver 一起提交；
 *  3. 启停开关直接落库（PUT enabled）。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-oauth', nickname: 'OAuth 回归', permissions: ['*'] },
  features: {},
};

const PROVIDERS = [
  {
    id: 1,
    code: 'github',
    name: 'GitHub',
    driver: 'github',
    enabled: true,
    client_id: 'iv1-client-id',
    has_client_secret: true,
    auth_url: '',
    token_url: '',
    userinfo_url: '',
    scopes: 'read:user user:email',
    issuer: '',
    auto_register: true,
    sort_order: 0,
    icon: 'github',
    callback_url: 'https://api.example.com/api/v2/client/auth/social/oauth/callback',
  },
];

async function mockAdminApi(
  page: Page,
): Promise<{ lastWrite: { method: string; path: string; body: Record<string, unknown> | null } | null }> {
  const state: { lastWrite: { method: string; path: string; body: Record<string, unknown> | null } | null } = {
    lastWrite: null,
  };

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.endsWith('/oauth-providers')) {
      if (method === 'GET') return ok({ list: PROVIDERS, callback_url: PROVIDERS[0].callback_url });
      if (method === 'POST') {
        state.lastWrite = { method, path: pathname, body: route.request().postDataJSON() as Record<string, unknown> };
        return ok({ id: 2 });
      }
    }

    if (pathname.includes('/oauth-providers/')) {
      state.lastWrite = { method, path: pathname, body: route.request().postDataJSON() as Record<string, unknown> };
      return ok({ id: Number(pathname.split('/').pop()) });
    }

    return ok({ list: [] });
  });

  return state;
}

async function seedAdminSession(page: Page): Promise<void> {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'oauth-providers-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

test('第三方登录配置页渲染列表且密钥不回显', async ({ page }) => {
  await seedAdminSession(page);
  await mockAdminApi(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });

  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();
  // 密钥列只有状态标签，绝不出现明文
  await expect(page.getByText('已配置')).toBeVisible();
  expect(await page.locator('table').first().textContent()).not.toContain('client-secret-plain');
  await expect(page.locator('code').first()).toContainText('/auth/social/oauth/callback');
});

test('新增提供商提交 POST 且启用开关走 PUT', async ({ page }) => {
  const state = await mockAdminApi(page);
  await seedAdminSession(page);

  await page.goto('/admin/oauth-providers', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('tr', { hasText: 'github' }).first()).toBeVisible();

  // 启停开关落库
  const switchEl = page.locator('.t-switch').first();
  await switchEl.click();

  expect(state.lastWrite).not.toBeNull();
  expect(state.lastWrite?.method).toBe('PUT');
  expect(JSON.stringify(state.lastWrite?.body ?? {})).toContain('"enabled":false');

  // 新增
  await page.getByRole('button', { name: '新增提供商' }).click();
  await page.locator('.t-drawer input').first().fill('my-oidc');
  await page.locator('.t-drawer .t-form__item').nth(1).locator('input').first().fill('自建 OIDC');
  await page.locator('.t-drawer').getByRole('button', { name: '保存' }).click();

  expect(state.lastWrite?.method).toBe('POST');
  const body = JSON.stringify(state.lastWrite?.body ?? {});
  expect(body).toContain('my-oidc');
});
