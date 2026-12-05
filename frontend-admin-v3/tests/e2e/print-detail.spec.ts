import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端详情页打印（订单 / 用户）。
 *
 * 与用户控制台的 print-detail.spec.ts 同一个口径：详情页给「打印」入口，
 * 打印态隐藏侧栏、顶栏、标签页、操作条与全部按钮，只留单据正文。
 * 打印排版本体在 shared/style/print.css。
 *
 * 设 PRINT_AUDIT_DIR 时输出 PDF/PNG 供改前改后对比，默认不写盘。
 */

const here = path.dirname(fileURLToPath(import.meta.url));

function printLabel(): string {
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  const dict = JSON.parse(fs.readFileSync(file, 'utf8')) as { common: { print: string } };
  return dict.common.print;
}

const ORDER_ID = 5001;
const USER_ID = 1000;

/**
 * 订单详情接口的外层是 `{ order: { basic, financial, user, product, timestamps } }`，
 * 由 src/api/admin/finance.ts 的 normalizeV2AdminOrderDetail 摊平（字段来源见该函数）。
 */
const ADMIN_ORDER = {
  order: {
    id: ORDER_ID,
    basic: {
      order_no: 'AORD-2026-5001',
      type: 'new',
      type_label: '新购',
      status: 1,
      quantity: 1,
      billing_cycle: 'monthly',
      billing_cycle_label: '月付',
    },
    financial: {
      amount: '128.00',
      discount: '8.00',
      paid_amount: '120.00',
      paid_at: '2026-11-20 10:05:00',
    },
    user: { id: USER_ID, username: 'demo-user', email: 'demo@example.com' },
    product: { id: 10, name: '香港 CN2 云服务器' },
    invoice: { id: 7001, invoice_no: 'INV-2026-7001' },
    timestamps: { created_at: '2026-11-20 10:00:00', updated_at: '2026-11-20 10:05:00' },
  },
};

const ADMIN_USER = {
  user: {
    id: USER_ID,
    username: 'demo-user',
    nickname: '演示用户',
    email: 'demo@example.com',
    phone: '13800000000',
    cash_balance: '120.00',
    status: 1,
    group_name: '默认分组',
    created_at: '2026-08-20 10:00:00',
  },
  stats: {},
  referral: null as Record<string, unknown> | null,
};

async function mockAdminApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'print-audit-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route(/\/api\/v2\/admin\/site(?:\?.*)?$/, async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });

  await page.route(/\/api\/v2\/client\/auth\/captcha-config(?:\?.*)?$/, async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok({ admin: { id: 1, username: 'cerbo', nickname: 'cerbo', email: 'a@example.com', permissions: ['*'] } });
    }

    if (url.pathname.endsWith(`/orders/${ORDER_ID}`)) {
      return ok(ADMIN_ORDER);
    }

    if (url.pathname.endsWith(`/users/${USER_ID}`)) {
      return ok(ADMIN_USER);
    }

    return ok({ list: [], total: 0 });
  });
}

async function dumpPrintArtifacts(page: Page, name: string) {
  const dir = process.env.PRINT_AUDIT_DIR;
  if (!dir) return;
  fs.mkdirSync(dir, { recursive: true });
  await page.emulateMedia({ media: 'print' });
  await page.pdf({ path: path.join(dir, `${name}.pdf`), format: 'A4', printBackground: false });
  await page.screenshot({ path: path.join(dir, `${name}.png`), fullPage: true });
  await page.emulateMedia({ media: 'screen' });
}

test.describe('管理端详情页打印', () => {
  test('订单详情：有打印入口，打印态只剩单据信息', async ({ page }) => {
    await mockAdminApi(page);
    await page.goto(`/admin/finance/orders/${ORDER_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.order-detail-page .record-detail-page').first()).toBeVisible();
    await expect(page.getByRole('button', { name: printLabel() })).toBeVisible();
    await expect(page.locator('.t-layout__sider')).toBeVisible();

    await dumpPrintArtifacts(page, 'after-admin-order');

    await page.emulateMedia({ media: 'print' });

    await expect(page.locator('.t-layout__sider')).toBeHidden();
    await expect(page.locator('.t-layout__header')).toBeHidden();
    await expect(page.locator('.record-detail-toolbar').first()).toBeHidden();
    await expect(page.getByRole('button', { name: printLabel() })).toBeHidden();
    await expect(page.locator('.order-detail-page .record-detail-page').first()).toBeVisible();
    await expect(page.locator('.order-detail-page')).toContainText(ADMIN_ORDER.order.basic.order_no);
  });

  test('用户详情：有打印入口，打印态只剩账户信息', async ({ page }) => {
    await mockAdminApi(page);
    await page.goto(`/admin/users/${USER_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.user-detail-page')).toBeVisible();
    await expect(page.getByRole('button', { name: printLabel() })).toBeVisible();

    await dumpPrintArtifacts(page, 'after-admin-user');

    await page.emulateMedia({ media: 'print' });

    await expect(page.locator('.t-layout__sider')).toBeHidden();
    await expect(page.locator('.detail-action-bar')).toBeHidden();
    await expect(page.locator('.user-detail-page')).toBeVisible();
    await expect(page.locator('.user-detail-page')).toContainText(ADMIN_USER.user.email);
  });
});
