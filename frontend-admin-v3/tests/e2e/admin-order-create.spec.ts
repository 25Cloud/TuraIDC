import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 后台代客下单入口回归。
 *
 * 这条链路是「选客户 → 选商品并配置 → 确认下单」三步，每一步都依赖上一个接口的结果：
 * 客户列表决定能不能进第二步，报价令牌决定能不能进第三步。所以用例按真实点击顺序走，
 * 断言重点不是样式，而是**步骤衔接**与**最终提交的 payload 属于被代下单的客户**。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-order', nickname: '下单回归', permissions: ['*'] },
  features: { auto_refund: false },
};

const CUSTOMERS = [
  { id: 71, nickname: '张三', email: 'zhangsan@example.test', cash_balance: '88.00' },
  { id: 72, nickname: '李四', email: 'lisi@example.test', cash_balance: '0.00' },
];

const PRODUCTS = [
  {
    id: 301,
    display_name: '香港CN2 · 2核2G',
    product_spec_display: '2核2G',
    category_full_name: '香港CN2 / 标准型',
    product_type: 'vps',
    product_type_label: '云服务器',
    primary_price: { cycle: 'monthly', amount: '100.00' },
    status: 1,
  },
];

const PRODUCT_DETAIL = {
  id: 301,
  display: { display_name: '香港CN2 · 2核2G', product_spec_display: '2核2G' },
  classification: { product_type: 'vps', product_type_label: '云服务器', category_full_name: '香港CN2 / 标准型' },
  pricing: { items: { monthly: '100.00' }, primary_price: { cycle: 'monthly', amount: '100.00' }, setup_fee: '0.00' },
  configuration: {
    console_template: 'compute',
    config_options: [
      {
        key: 'bandwidth',
        label: '带宽',
        type: 'select',
        options: [
          { label: '10M', value: '10m' },
          { label: '20M', value: '20m' },
        ],
      },
    ],
  },
  purchase_requirements: {},
  provisioning: { stock: -1 },
  lifecycle: { status: 1, lifecycle_status: 'active' },
  statistics: {},
  timestamps: {},
};

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'order-create-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

interface MockHandle {
  lastStorePayload: () => Record<string, unknown> | null;
  quoteCalls: () => number;
}

async function mockAdminApi(page: Page): Promise<MockHandle> {
  let storePayload: Record<string, unknown> | null = null;
  let quoteCalls = 0;

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.endsWith('/users')) {
      return ok({ list: CUSTOMERS, total: CUSTOMERS.length, page: 1, page_size: 20 });
    }

    if (pathname.endsWith('/products')) {
      return ok({ list: PRODUCTS, total: PRODUCTS.length, page: 1, page_size: 20 });
    }

    if (/\/products\/\d+$/.test(pathname)) return ok({ product: PRODUCT_DETAIL });

    if (pathname.endsWith('/orders/quote')) {
      quoteCalls += 1;
      const body = route.request().postDataJSON() as Record<string, unknown>;
      return ok({
        product_id: body.product_id,
        quote_token: 'q'.repeat(48),
        quote_expires_at: '2099-01-01T00:00:00+08:00',
        billing_cycle: body.billing_cycle,
        quantity: 1,
        base_amount: '100.00',
        config_amount: '0.00',
        discount_amount: '0.00',
        total_amount: '100.00',
      });
    }

    if (pathname.endsWith('/orders')) {
      storePayload = route.request().postDataJSON() as Record<string, unknown>;
      return ok({
        settled: storePayload.settle === 'paid',
        invoice: { id: 9001, order_id: 5001, status: storePayload.settle === 'paid' ? 1 : 0 },
      });
    }

    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });

  return {
    lastStorePayload: () => storePayload,
    quoteCalls: () => quoteCalls,
  };
}

test.describe('后台代客下单', () => {
  test('三步流程走通，下单 payload 属于被代下单的客户', async ({ page }) => {
    await seedAdminSession(page);
    const handle = await mockAdminApi(page);

    await page.goto('/admin/orders/create');
    await expect(page.locator('.admin-order-create-page')).toBeVisible({ timeout: 20_000 });

    // 第一步：客户列表
    await expect(page.locator('.admin-order-create-page')).toContainText('张三');
    await page.locator('.admin-order-create-page .t-table:visible tbody tr').first().click();

    // 第二步：商品列表
    await expect(page.locator('.selected-customer')).toContainText('张三');
    await page.locator('.admin-order-create-page .t-table:visible tbody tr').first().click();

    await page.getByRole('button', { name: '计算价格' }).click();
    await expect(page.locator('.quote-result')).toContainText('100.00');
    await page.getByRole('button', { name: '下一步' }).click();

    // 第三步：确认
    await expect(page.locator('.confirm-grid')).toBeVisible();
    await page.getByPlaceholder('选填，会写入订单备注').fill('电话下单');

    const storeRequest = page.waitForRequest(
      (request) => request.url().endsWith('/api/v2/admin/orders') && request.method() === 'POST',
    );
    await page.getByRole('button', { name: '确认下单' }).click();

    const payload = (await storeRequest).postDataJSON() as Record<string, unknown>;
    expect(payload).toMatchObject({
      user_id: 71,
      product_id: 301,
      billing_cycle: 'monthly',
      settle: 'invoice',
      remark: '电话下单',
    });
    expect(String(payload.quote_token ?? '')).toHaveLength(48);
    expect(handle.quoteCalls()).toBeGreaterThan(0);
    // waitForRequest 在请求发出时就返回，mock route handler 可能还没写入捕获变量，轮询等待。
    await expect.poll(() => handle.lastStorePayload()).not.toBeNull();
  });

  test('只生成账单与直接入账是两个不同选项', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);

    await page.goto('/admin/orders/create');
    await expect(page.locator('.admin-order-create-page')).toBeVisible({ timeout: 20_000 });

    await page.locator('.admin-order-create-page .t-table:visible tbody tr').first().click();
    await page.locator('.admin-order-create-page .t-table:visible tbody tr').first().click();
    await page.getByRole('button', { name: '计算价格' }).click();
    await page.getByRole('button', { name: '下一步' }).click();

    // 默认「只生成账单」
    await expect(page.getByLabel('只生成账单')).toBeChecked();

    await page.getByText('直接入账（线下已收款）').click();

    const storeRequest = page.waitForRequest(
      (request) => request.url().endsWith('/api/v2/admin/orders') && request.method() === 'POST',
    );
    await page.getByRole('button', { name: '确认下单' }).click();

    const payload = (await storeRequest).postDataJSON() as Record<string, unknown>;
    expect(payload.settle).toBe('paid');
  });

  test('侧栏财务分组出现代客下单入口', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);

    await page.goto('/admin/dashboard');
    await expect(page.locator('nav')).toContainText('代客下单', { timeout: 20_000 });
  });
});
