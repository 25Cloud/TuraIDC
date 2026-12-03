import fs from 'node:fs';
import path from 'node:path';

import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 控制台「接口失败态」回归。
 *
 * 背景：shared 的 DataState 之前只有 loading / empty 两态，接口失败时列表必然是空的，
 * 页面就渲染成「暂无数据」——用户分不清「本来就没有」和「加载失败」，也没有重试入口。
 * 本用例把认证请求放行、只让数据接口返回 500，断言每个页面出现「加载失败」+「重新加载」；
 * 点重试（接口恢复）后必须重新发请求并渲染出内容。
 */

const SHOT_DIR = 'C:\\Users\\Public\\error-state-fix';

const USER_INFO = {
  id: 1,
  name: 'e2e 用户',
  nickname: 'e2e 用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '1234.56',
  is_verified: 1,
  created_at: '2026-08-20 10:00:00',
};

/** 各页面「恢复后」返回的业务数据；键是 url pathname 的后缀 */
const RECOVERED: Record<string, () => unknown> = {
  '/services/grouped-overview': () => ({
    total: 1,
    category_total: 1,
    list: [],
    catalog_types: [{ label: '云服务器', value: 'vps', icon: 'cloud', count: 1 }],
  }),
  '/client/services': () => ({
    list: [
      {
        id: 101,
        name: '重试成功的云服务器',
        status: 1,
        billing_cycle: 'monthly',
        expires_at: '2027-01-01 00:00:00',
        auto_renew: 1,
        product: { type_label: '云服务器', group_name: '香港', console_template: 'default' },
        upstream: { dedicated_ip: '1.1.1.1', os: 'ubuntu 22.04' },
        specs: [],
        remark: '',
      },
    ],
    total: 1,
  }),
  '/client/orders': () => ({
    list: [
      {
        id: 9001,
        order_no: 'ORD-RETRY-001',
        type_label: '新购',
        status: 1,
        amount: '99.00',
        product_name: '重试成功的订单商品',
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
  }),
  '/client/invoices': () => ({
    list: [
      {
        id: 7001,
        invoice_no: 'INV-RETRY-001',
        status: 1,
        amount: '88.00',
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
  }),
  '/client/tickets': () => ({
    list: [
      {
        id: 6001,
        subject: '重试成功的工单主题',
        status: 1,
        priority: 2,
        department: 'support',
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
  }),
  '/client/notices': () => ({
    list: [
      {
        id: 5001,
        title: '重试成功的公告标题',
        summary: '公告摘要',
        content: '公告正文',
        publish_at: '2026-08-20 10:00:00',
        created_at: '2026-08-20 10:00:00',
      },
    ],
    total: 1,
    categories: [],
  }),
  '/client/api-keys': () => ({
    list: [
      {
        id: 4001,
        name: '重试成功的密钥',
        key_prefix: 'tk_live_',
        secret_last4: 'abcd',
        status: 'enabled',
        created_at: '2026-08-20 10:00:00',
      },
    ],
  }),
  // 首页首屏的六个核心请求
  '/client/finance/ledger/summary': () => ({
    cash_balance: '1234.56',
    total_out: '0.00',
    recharge_in: '0.00',
    invoice_payment_out: '0.00',
    unpaid_count: 0,
    unpaid_amount: '0.00',
    total_invoices: 0,
  }),
  '/client/coupons/summary': () => ({ total: 0, available: 0, used_up: 0, expired: 0 }),
  '/client/referral/overview': () => ({ available_coupons: 0 }),
};

interface MockHandle {
  /** 让数据接口恢复正常 */
  recover: () => void;
  /** 某个数据接口被请求的次数（用于断言重试真的重新取数） */
  hits: (suffix: string) => number;
}

async function mockConsoleApi(page: Page): Promise<MockHandle> {
  const state = { failing: true };
  const counts = new Map<string, number>();

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'error-state-e2e-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    // 认证请求永远放行：否则连控制台外壳都进不去，测的就不是数据失败态了
    if (pathname.endsWith('/auth/info')) return ok(USER_INFO);
    if (pathname.endsWith('/auth/notification-preferences')) return ok({});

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

    // 其余接口（未单独造数据）在失败期也一起 500，避免漏网导致页面「看起来正常」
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

/** 失败态断言：错误块 + 「加载失败」+「重新加载」按钮 */
async function expectErrorState(page: Page) {
  const alert = page.locator('.data-state__error[role="alert"]').first();
  await expect(alert).toBeVisible({ timeout: 15_000 });
  await expect(alert).toContainText('加载失败');
  await expect(alert.getByRole('button', { name: '重新加载' })).toBeVisible();
  return alert;
}

test.describe('控制台：数据接口 500 时的失败态与重试', () => {
  test('实例列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-services-error');

    const before = api.hits('/client/services');
    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('重试成功的云服务器').first()).toBeVisible();
    expect(api.hits('/client/services')).toBeGreaterThan(before);
    await shot(page, 'console-services-recovered');
  });

  test('订单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/orders', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-orders-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('ORD-RETRY-001').first()).toBeVisible();
    await shot(page, 'console-orders-recovered');
  });

  test('账单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/invoices', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-invoices-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('INV-RETRY-001').first()).toBeVisible();
    await shot(page, 'console-invoices-recovered');
  });

  test('工单列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/tickets', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-tickets-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('重试成功的工单主题').first()).toBeVisible();
    await shot(page, 'console-tickets-recovered');
  });

  test('公告列表：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/notices', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-notices-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('重试成功的公告标题').first()).toBeVisible();
    await shot(page, 'console-notices-recovered');
  });

  test('API 密钥：失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/api-keys', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-api-keys-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.getByText('重试成功的密钥').first()).toBeVisible();
    await shot(page, 'console-api-keys-recovered');
  });

  test('首页：核心接口全失败显示加载失败，重试后渲染内容', async ({ page }) => {
    const api = await mockConsoleApi(page);
    await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });
    await expectErrorState(page);
    await shot(page, 'console-dashboard-error');

    api.recover();
    await page.locator('.data-state__error').first().getByRole('button', { name: '重新加载' }).click();

    await expect(page.locator('.data-state__error')).toHaveCount(0, { timeout: 15_000 });
    await expect(page.locator('.summary-grid')).toBeVisible();
    // 余额来自 finance/ledger/summary，重试后应是恢复接口里的数字而不是 0
    await expect(page.locator('.summary-grid')).toContainText('1234.56');
    await shot(page, 'console-dashboard-recovered');
  });
});
