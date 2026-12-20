import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 客户端 Passkey（WebAuthn）。
 *
 * 锁住三件事：
 *  1. 登录页有「用通行密钥登录」入口，且在账号密码/验证码之后（纵向排列）；
 *  2. 未填账号时点它会提示先填账号，而不是静默失败；
 *  3. 安全设置页的通行密钥那一条读真实状态（已绑定 N 个）并能打开管理弹窗。
 */

const PASSKEY_ITEM = {
  id: 11,
  label: 'MacBook 触控 ID',
  transports: ['internal'],
  created_at: '2026-12-20T10:00:00+08:00',
  last_used_at: null as string | null,
};

async function seedClientSession(page: Page): Promise<void> {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'passkey-e2e-token');
  });
}

async function mockClientApi(page: Page, items: Array<Record<string, unknown>> = [PASSKEY_ITEM]) {
  const calls: string[] = [];

  await page.route('**/api/v2/site/**', async (route: Route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点', captcha_enabled: false } }),
    });
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
    calls.push(pathname);

    if (pathname.endsWith('/auth/passkey') && route.request().method() === 'GET') return ok({ items });

    if (pathname.endsWith('/auth/passkey/login/options')) {
      return ok({
        publicKey: {
          challenge: 'bG9naW4tY2hhbGxlbmdl',
          rpId: 'localhost',
          timeout: 60000,
          allowCredentials: [{ type: 'public-key', id: 'Y3JlZGVudGlhbC1pZA' }],
          userVerification: 'required',
        },
        challenge_token: 'login-challenge-token',
        user_id: 9,
      });
    }

    if (pathname.endsWith('/auth/captcha-config')) return ok({ enabled: false, scene: 'client_login' });

    if (pathname.endsWith('/auth/info')) {
      return ok({ id: 9, email: 'user@example.com', nickname: '测试用户', display_name: '测试用户' });
    }

    return ok({});
  });

  return calls;
}

test.describe('客户端 Passkey', () => {
  test('登录页有通行密钥入口，且在账号密码之后纵向排列', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/login', { waitUntil: 'domcontentloaded' });

    const submit = page.getByRole('button', { name: '登录', exact: true }).first();
    const passkey = page.getByRole('button', { name: /通行密钥登录|Sign in with a passkey/ });
    await expect(passkey).toBeVisible();

    const submitBox = await submit.boundingBox();
    const passkeyBox = await passkey.boundingBox();
    // 通行密钥入口在提交按钮下方，而不是并排
    expect(passkeyBox?.y ?? 0).toBeGreaterThan((submitBox?.y ?? 0) + (submitBox?.height ?? 0) - 1);
  });

  test('未填账号时点通行密钥登录会提示先填账号', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/login', { waitUntil: 'domcontentloaded' });

    await page.getByRole('button', { name: /通行密钥登录|Sign in with a passkey/ }).click();
    await expect(page.getByText(/请先填写账号|Fill in your account/)).toBeVisible();
    await expect(page).toHaveURL(/\/client\/login/);
  });

  test('安全设置页展示已绑定的通行密钥数量并打开管理弹窗', async ({ page }) => {
    await seedClientSession(page);
    const calls = await mockClientApi(page);
    await page.goto('/client/security', { waitUntil: 'domcontentloaded' });

    // 安全页那一条读真实列表：有 1 个绑定就显示「已绑定 1 个」
    await expect(page.getByText('已绑定 1 个', { exact: true })).toBeVisible();
    expect(calls.some((item) => item.endsWith('/auth/passkey'))).toBe(true);

    // 安全页有多条「管理」按钮（两步验证 / 通行密钥），按所在行锁定通行密钥那条
    await page
      .locator('.security-item', { hasText: '通行密钥' })
      .getByRole('button', { name: /^(管理|Manage)$/ })
      .click();
    // 页面里多个弹窗常驻 DOM（未打开时 display:none），按内容锁定通行密钥那个
    await expect(page.locator('.t-dialog__body', { hasText: 'MacBook 触控 ID' })).toBeVisible();
    await expect(page.getByRole('button', { name: /添加通行密钥|Add passkey/ })).toBeVisible();
  });
});
