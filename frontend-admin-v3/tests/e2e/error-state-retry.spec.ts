import fs from 'node:fs';
import path from 'node:path';

import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端「接口失败态」回归。
 *
 * 背景：管理端的列表页此前只有 loading，请求失败时 catch 里清空列表就结束，
 * 页面渲染成「暂无数据 / 0 条」——管理员看不出是接口挂了还是没有数据，也无重试入口。
 * 这些页面现在统一用 shared 的 DataState 错误态（失败主文案 + 具体原因 + 重新加载）。
 *
 * 用例把认证请求放行、让数据接口返回 500，断言错误块出现；点「重新加载」前恢复接口，
 * 断言错误块消失且真的渲染出内容。
 */

const SHOT_DIR = 'C:\\Users\\Public\\error-state-fix';

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-admin', nickname: '失败态管理员', permissions: ['*'] },
  features: {},
};

/** 恢复后各接口返回的业务数据；键为 pathname 后缀 */
const RECOVERED: Record<string, () => unknown> = {
  '/dashboard/stats': () => ({}),
  '/dashboard/monthly-revenue': () => ({ month_label: '2026年12月', revenue_by_product: [], daily_revenue: [] }),
  '/dashboard/recent-invoices': () => ({
    recent_invoices: [
      { id: 1, invoice_no: 'INV-A-RETRY', status: 1, amount: '20.00', created_at: '2026-08-20 10:00:00' },
    ],
  }),
  '/users': () => ({
    list: [{ id: 1, email: 'retry@example.test', nickname: '重试用户', status: 1, cash_balance: '0.00' }],
    total: 1,
  }),
  '/orders': () => ({
    list: [
      {
        id: 1,
        order_no: 'ORD-A-RETRY',
        status: 1,
        amount: '10.00',
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
  }),
  '/invoices': () => ({
    list: [{ id: 1, invoice_no: 'INV-A-RETRY', status: 1, amount: '20.00', created_at: '2026-08-20 10:00:00' }],
    total: 1,
  }),
  '/services': () => ({
    list: [{ id: 1, name: '重试成功的实例', status: 1, created_at: '2026-08-20 10:00:00' }],
    total: 1,
  }),
  '/tickets': () => ({
    list: [{ id: 1, subject: '重试成功的工单', status: 1, priority: 2, created_at: '2026-08-20 10:00:00' }],
    total: 1,
  }),
  '/products': () => ({
    list: [
      {
        id: 1,
        name: '重试成功的商品',
        product_name: '重试成功的商品',
        status: 1,
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
  }),
  '/logs/system': () => ({
    // 行内容由 message_excerpt 映射出 message（见 src/api/admin/logs.ts 的 toLegacyLogRow）
    list: [{ id: 1, type: 'system', message_excerpt: '重试成功的日志', created_at: '2026-08-20 10:00:00' }],
    total: 1,
  }),
};

interface MockHandle {
  recover: () => void;
  hits: (suffix: string) => number;
}

async function mockAdminApi(page: Page): Promise<MockHandle> {
  const state = { failing: true };
  const counts = new Map<string, number>();

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'error-state-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    // 认证放行：否则进不了后台外壳，测的就不是数据失败态了
    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    for (const suffix of Object.keys(RECOVERED)) {
      if (pathname.endsWith(suffix)) {
        counts.set(suffix, (counts.get(suffix) || 0) + 1);
        if (state.failing) {
          return route.fulfill({
            status: 500,
            contentType: 'application/json',
            body: JSON.stringify({ code: 50000, message: '服务器开小差了' }),
          });
        }
        return ok(RECOVERED[suffix]());
      }
    }

    if (state.failing) {
      return route.fulfill({
        status: 500,
        contentType: 'application/json',
        body: JSON.stringify({ code: 50000, message: '服务器开小差了' }),
      });
    }
    return ok({ list: [], total: 0 });
  });

  return {
    recover: () => {
      state.failing = false;
    },
    hits: (suffix: string) => counts.get(suffix) || 0,
  };
}

async function shot(page: Page, name: string) {
  fs.mkdirSync(SHOT_DIR, { recursive: true });
  await page.screenshot({ path: path.join(SHOT_DIR, `${name}.png`), fullPage: false });
}

async function expectErrorState(page: Page) {
  const alert = page.locator('.data-state__error[role="alert"]').first();
  await expect(alert).toBeVisible({ timeout: 15_000 });
  await expect(alert).toContainText('加载失败');
  await expect(alert.getByRole('button', { name: '重新加载' })).toBeVisible();
  return alert;
}

async function retryFromErrorBlock(page: Page) {
  await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();
  await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
}

test.describe('管理端：数据接口 500 时的失败态与重试', () => {
  test('首页：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-dashboard-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.locator('.dashboard-page')).toBeVisible();
    await shot(page, 'admin-dashboard-recovered');
  });

  test('用户列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/users', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-users-error');

    const before = api.hits('/users');
    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.locator('.users-desktop-table')).toBeVisible();
    await expect(page.getByText('retry@example.test').first()).toBeVisible();
    expect(api.hits('/users')).toBeGreaterThan(before);
    await shot(page, 'admin-users-recovered');
  });

  test('订单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/finance/orders', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-orders-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.getByText('ORD-A-RETRY').first()).toBeVisible();
    await shot(page, 'admin-orders-recovered');
  });

  test('账单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/finance/invoices', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-invoices-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.getByText('INV-A-RETRY').first()).toBeVisible();
    await shot(page, 'admin-invoices-recovered');
  });

  test('实例列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/services', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-services-error');

    api.recover();
    await retryFromErrorBlock(page);

    // 「实例」列固定渲染「实例 #id」，用行内容断言比造 name 字段更贴近真实列定义
    await expect(page.locator('.t-table tbody tr').first()).toContainText('实例 #1');
    await shot(page, 'admin-services-recovered');
  });

  test('工单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/tickets', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-tickets-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.getByText('重试成功的工单').first()).toBeVisible();
    await shot(page, 'admin-tickets-recovered');
  });

  test('商品列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-products-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.getByText('重试成功的商品').first()).toBeVisible();
    await shot(page, 'admin-products-recovered');
  });

  test('操作日志：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockAdminApi(page);
    await page.goto('/admin/logs', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'admin-logs-error');

    api.recover();
    await retryFromErrorBlock(page);

    await expect(page.getByText('重试成功的日志').first()).toBeVisible();
    await shot(page, 'admin-logs-recovered');
  });
});
