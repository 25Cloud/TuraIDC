import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 详情页打印（账单 / 发票 / 订单）。
 *
 * 真实诉求：客户要纸质或 PDF 归档，过去按 Ctrl+P 会把侧栏、顶栏、操作按钮和页脚
 * 一起印出去。这里钉住三件事：
 *  1) 详情页工具栏有「打印」按钮（列表页没有）；
 *  2) 打印态下外壳（侧栏 / 顶栏 / 标签页 / 面包屑 / 操作条 / 按钮）全部隐藏；
 *  3) 打印态下核心信息（单号、金额、状态、时间）仍在可见内容里。
 *
 * 打印排版本体在 shared/style/print.css，本文件只验证「该藏的藏了、该在的在」。
 * 设 PRINT_AUDIT_DIR 时顺带输出 PDF（改前/改后对比用），默认不写盘。
 */

const here = path.dirname(fileURLToPath(import.meta.url));

/** 从语言包取按钮文案：页面语言随浏览器偏好，写死中文会在别的语言环境整片变红。 */
function printLabel(): string {
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  const dict = JSON.parse(fs.readFileSync(file, 'utf8')) as { common: { print: string } };
  return dict.common.print;
}

const ORDER_ID = 9001;
const INVOICE_ID = 7001;

const ORDER_DETAIL = {
  id: ORDER_ID,
  order_no: 'ORD-2026-9001',
  type: 'new',
  type_label: '新购',
  status: 1,
  amount: '128.00',
  discount: '8.00',
  paid_amount: '120.00',
  quantity: 1,
  billing_cycle: 'monthly',
  billing_cycle_label: '月付',
  product_name: '香港 CN2 云服务器',
  product_type: 'vps',
  created_at: '2026-11-20 10:00:00',
  paid_at: '2026-11-20 10:05:00',
  snapshot: [] as unknown[],
};

/**
 * 账单详情接口的外层是 `{ invoice: { basic, financial, timestamps, items } }`，
 * 由 src/api/client.ts 的 normalizeV2InvoiceDetail 摊平（字段来源见该函数）。
 */
const INVOICE_DETAIL = {
  invoice: {
    id: INVOICE_ID,
    basic: {
      invoice_no: 'INV-2026-7001',
      type: 'new',
      type_label: '新购',
      status: 1,
      billing_cycle: 'monthly',
      quantity: 1,
      due_date: '2026-11-27 23:59:59',
    },
    display: {
      product_display_name: '香港 CN2 云服务器',
      combined_display_name: '香港 CN2 云服务器',
    },
    financial: {
      amount: '128.00',
      discount: '8.00',
      paid_amount: '120.00',
      payable_amount: '0.00',
      paid_at: '2026-11-20 10:05:00',
    },
    timestamps: { created_at: '2026-11-20 10:00:00', updated_at: '2026-11-20 10:05:00' },
    payment_options: { pay_methods: [] as unknown[], payment_security: { can_pay: false }, can_cancel: false },
    items: [{ description: '香港 CN2 云服务器 · 月付', quantity: 1, amount: '128.00' }],
  },
};

async function mockClientApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'print-audit-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok({ id: 1000, name: 'e2e用户', nickname: 'e2e用户', email: 'e2e@example.com', cash_balance: '0.00' });
    }

    if (url.pathname.endsWith(`/orders/${ORDER_ID}`)) {
      return ok(ORDER_DETAIL);
    }

    if (url.pathname.endsWith(`/invoices/${INVOICE_ID}`)) {
      return ok(INVOICE_DETAIL);
    }

    return ok({});
  });
}

/** 打印态截图与 PDF：只在本机审计时写盘，不污染仓库。 */
async function dumpPrintArtifacts(page: Page, name: string) {
  const dir = process.env.PRINT_AUDIT_DIR;
  if (!dir) return;
  fs.mkdirSync(dir, { recursive: true });
  await page.emulateMedia({ media: 'print' });
  await page.pdf({ path: path.join(dir, `${name}.pdf`), format: 'A4', printBackground: false });
  await page.screenshot({ path: path.join(dir, `${name}.png`), fullPage: true });
  await page.emulateMedia({ media: 'screen' });
}

test.describe('详情页打印', () => {
  test('订单详情：有打印入口，打印态只剩单据信息', async ({ page }) => {
    await mockClientApi(page);
    await page.goto(`/client/orders/${ORDER_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.order-detail-page')).toBeVisible();
    const printButton = page.getByRole('button', { name: printLabel() });
    await expect(printButton).toBeVisible();

    // 屏幕态：外壳正常显示，按钮可用
    await expect(page.locator('.t-layout__sider')).toBeVisible();

    await dumpPrintArtifacts(page, 'after-console-order');

    await page.emulateMedia({ media: 'print' });

    // 外壳与交互控件不该占纸
    await expect(page.locator('.t-layout__sider')).toBeHidden();
    await expect(page.locator('.t-layout__header')).toBeHidden();
    await expect(page.locator('.detail-toolbar')).toBeHidden();
    await expect(page.locator('.order-breadcrumb')).toBeHidden();
    await expect(page.getByRole('button', { name: printLabel() })).toBeHidden();

    // 核心信息还在
    await expect(page.locator('.order-detail-page')).toBeVisible();
    await expect(page.locator('.order-detail-page')).toContainText(ORDER_DETAIL.order_no);
    await expect(page.locator('.order-detail-page')).toContainText('128.00');
  });

  test('账单（发票）详情：有打印入口，打印态只剩单据信息', async ({ page }) => {
    await mockClientApi(page);
    await page.goto(`/client/invoices/${INVOICE_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.invoice-detail-page')).toBeVisible();
    await expect(page.getByRole('button', { name: printLabel() })).toBeVisible();

    await dumpPrintArtifacts(page, 'after-console-invoice');

    await page.emulateMedia({ media: 'print' });

    await expect(page.locator('.t-layout__sider')).toBeHidden();
    await expect(page.locator('.t-layout__header')).toBeHidden();
    await expect(page.locator('.detail-toolbar')).toBeHidden();
    await expect(page.getByRole('button', { name: printLabel() })).toBeHidden();
    await expect(page.locator('.invoice-detail-page')).toBeVisible();
    await expect(page.locator('.invoice-detail-page')).toContainText(INVOICE_DETAIL.invoice.basic.invoice_no);
  });

  test('列表页不提供打印入口（打印列表没有业务意义）', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/orders', { waitUntil: 'domcontentloaded' });

    await expect(page.getByRole('button', { name: printLabel() })).toHaveCount(0);
  });
});
