import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 支付方式展示目录（管理端）。
 *
 * 用户端只该看到「支付宝」「微信」，渠道/支付系统名一律不出现；管理员需要能改
 * 展示名、图标、slug、排序，能启用/禁用、编辑、删除，并能一键补齐默认两种方式。
 * 这里锁住四件事：
 *  1. 支付域工具栏进得去抽屉，默认两条方式都在；
 *  2. 编辑展示名走 PUT，slug 跟着一起带上（后端据此拒绝改 slug）；
 *  3. 表格里的启停开关直接落库（PUT enabled=false）；
 *  4. 删除要经二次确认，确认后发 DELETE。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-method', nickname: '方式回归', permissions: ['*'] },
  features: {},
};

const PAYMENT_PLUGIN = {
  id: 7,
  domain: 'payment',
  slug: 'epay',
  key: 'epay',
  name: '易支付',
  version: '1.4.0',
  status: 1,
  is_installed: true,
  is_enabled: true,
  can_enable: true,
  capabilities: ['precreate', 'query', 'refund', 'notify_verify'],
  config_schema: [{ key: 'enabled', title: '启用', type: 'switch' }],
  config: {},
  has_secret_values: {},
  secret_previews: {},
};

const METHODS = [
  {
    id: 1,
    method_key: 'alipay',
    display_name: '支付宝',
    icon: 'alipay',
    description: '推荐使用',
    enabled: true,
    sort_order: 10,
  },
  {
    id: 2,
    method_key: 'wxpay',
    display_name: '微信支付',
    icon: 'wxpay',
    description: '',
    enabled: true,
    sort_order: 20,
  },
  {
    id: 3,
    method_key: 'unionpay',
    display_name: '云闪付',
    icon: 'https://cdn.example.test/unionpay.png',
    description: '银联二维码',
    enabled: false,
    sort_order: 30,
  },
];

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'payment-method-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

interface MockHandle {
  lastWrite: () => { method: string; body: Record<string, unknown> | null } | null;
}

async function mockAdminApi(page: Page): Promise<MockHandle> {
  let lastWrite: { method: string; body: Record<string, unknown> | null } | null = null;

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.includes('/payment-methods/defaults')) return ok({ list: METHODS });

    if (/\/payment-methods\/\d+$/.test(pathname)) {
      lastWrite = {
        method,
        body: method === 'DELETE' ? null : (route.request().postDataJSON() as Record<string, unknown>),
      };
      return ok({ method: METHODS[0] });
    }

    if (pathname.endsWith('/payment-methods')) {
      if (method === 'POST') {
        lastWrite = { method, body: route.request().postDataJSON() as Record<string, unknown> };
        return ok({ method: METHODS[0] });
      }
      return ok({ list: METHODS });
    }

    if (pathname.endsWith('/integration-plugins')) {
      return ok({ list: [PAYMENT_PLUGIN], total: 1, page: 1, page_size: 20 });
    }

    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });

  return { lastWrite: () => lastWrite };
}

async function openDrawer(page: Page) {
  await page.goto('/admin/integration-plugins/payment');
  const entry = page.getByRole('button', { name: '支付方式展示' });
  await expect(entry).toBeVisible({ timeout: 20_000 });
  await entry.click();
  await expect(page.locator('.payment-methods')).toBeVisible();
}

test.describe('支付方式展示目录', () => {
  test('支付域能打开抽屉，看到默认两种方式与新增/初始化入口', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openDrawer(page);

    const drawer = page.locator('.payment-methods');
    await expect(drawer).toContainText('支付宝');
    await expect(drawer).toContainText('微信支付');
    // slug 与说明都在表格里
    await expect(drawer).toContainText('alipay');
    await expect(drawer).toContainText('wxpay');
    await expect(drawer).toContainText('推荐使用');
    await expect(drawer.locator('tbody tr')).toHaveCount(3);
    // http(s) 图标走 <img>，令牌走本地品牌图标
    await expect(drawer.locator('img[src="https://cdn.example.test/unionpay.png"]')).toBeVisible();

    await expect(page.getByRole('button', { name: '初始化默认两种方式' })).toBeVisible();
    await expect(page.getByRole('button', { name: '新增支付方式' })).toBeVisible();
  });

  test('编辑展示名提交 PUT，slug 不可改', async ({ page }) => {
    await seedAdminSession(page);
    const handle = await mockAdminApi(page);
    await openDrawer(page);

    const alipayRow = page.locator('.payment-methods tbody tr', { hasText: 'alipay' });
    await alipayRow.getByRole('button', { name: '编辑' }).click();
    await expect(page.locator('.method-form')).toBeVisible();

    // slug 编辑时禁用
    await expect(page.getByPlaceholder('alipay / wxpay', { exact: true })).toBeDisabled();

    await page.getByPlaceholder('例如：支付宝').fill('支付宝扫码');

    const saveRequest = page.waitForRequest(
      (request) => /\/payment-methods\/\d+$/.test(new URL(request.url()).pathname) && request.method() === 'PUT',
    );
    await page.getByRole('button', { name: '保存' }).click();

    const payload = (await saveRequest).postDataJSON() as Record<string, unknown>;
    expect(payload.display_name).toBe('支付宝扫码');
    expect(payload.method_key).toBe('alipay');
    expect(handle.lastWrite()?.body).not.toBeNull();
  });

  test('表格内直接禁用某个方式', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openDrawer(page);

    const wxpayRow = page.locator('.payment-methods tbody tr', { hasText: 'wxpay' });
    const saveRequest = page.waitForRequest(
      (request) => /\/payment-methods\/\d+$/.test(new URL(request.url()).pathname) && request.method() === 'PUT',
    );
    await wxpayRow.locator('.t-switch').click();

    const payload = (await saveRequest).postDataJSON() as Record<string, unknown>;
    expect(payload.method_key).toBe('wxpay');
    expect(payload.enabled).toBe(false);
  });

  test('删除需要二次确认，确认后发 DELETE', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openDrawer(page);

    const unionpayRow = page.locator('.payment-methods tbody tr', { hasText: 'unionpay' });
    await unionpayRow.getByRole('button', { name: '删除' }).click();

    const deleteRequest = page.waitForRequest(
      (request) => /\/payment-methods\/\d+$/.test(new URL(request.url()).pathname) && request.method() === 'DELETE',
    );
    await page.locator('.t-popup:visible').getByRole('button', { name: '确认删除' }).click();

    expect((await deleteRequest).url()).toContain('/payment-methods/3');
  });
});
