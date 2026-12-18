import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 用户详情 → 账单退款弹窗：原路退款的可选性来自后端 refund_actions。
 *
 * 生产案例 INV202612171944043199：用户先充值 13 元再用余额付 20 元。余额扣款
 * 不产生第三方 payments 记录，后端判定 can_balance=true / can_original=false
 * 并给出原因。前端此前自己按 `gateway === 'alipay'` 猜，既与后端口径不一致，
 * 也拿不到不可选的原因。
 */

const USER_ID = 1831;
const INVOICE_ID = 813184;

const USER = {
  id: USER_ID,
  email: 'refund-e2e@example.com',
  phone: '13800000000',
  nickname: '退款测试用户',
  display_name: '退款测试用户',
  status: 1,
  cash_balance: '0.00',
  opened_product_count: 0,
  verification_status: 0,
  is_verified: 0,
  created_at: '2026-12-17 19:43:00',
};

const INVOICE_ROW = {
  id: INVOICE_ID,
  invoice_no: 'INV202612171944043199',
  amount: '20.00',
  paid_amount: '20.00',
  status: 1,
  status_label: '已支付',
  type: 'new',
  type_label: '新购账单',
  created_at: '2026-12-17 19:44:04',
  paid_at: '2026-12-17 19:44:13',
};

async function mockAdminApi(page: Page, refundActions: Record<string, unknown>): Promise<{ refundBodies: unknown[] }> {
  const refundBodies: unknown[] = [];

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'invoice-refund-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'refund-test', nickname: 'refund-test', permissions: ['*'] } });
    }
    if (url.pathname.endsWith(`/users/${USER_ID}`) && method === 'GET') {
      return respond({ user: USER });
    }
    if (url.pathname.endsWith(`/users/${USER_ID}/invoices`) && method === 'GET') {
      return respond({ list: [INVOICE_ROW], total: 1, page: 1, page_size: 20 });
    }
    if (url.pathname.endsWith(`/users/${USER_ID}/invoices/${INVOICE_ID}`) && method === 'GET') {
      return respond({
        ...INVOICE_ROW,
        items: [],
        payments: [],
        payment_summary: null,
        refund_actions: refundActions,
      });
    }
    if (url.pathname.endsWith(`/users/${USER_ID}/invoices/${INVOICE_ID}/refunds`) && method === 'POST') {
      refundBodies.push(route.request().postDataJSON());
      return respond({ ok: true });
    }

    return respond({});
  });

  return { refundBodies };
}

/**
 * 打开账单退款弹窗：用户详情 → 账单表格里点账单号打开详情抽屉 → 抽屉里「退款」。
 * 账单表格在用户详情页的账单分区（不需要切 tab），行内账单号是 .user-link。
 */
async function openInvoiceRefundDialog(page: Page) {
  // ?tab=invoices 直接落在账单分区（页面从 query 读 activeTab，省一次点击）
  await page.goto(`/admin/users/${USER_ID}?tab=invoices`, { waitUntil: 'domcontentloaded' });

  const invoiceLink = page.locator('.user-link', { hasText: 'INV202612171944043199' }).first();
  await expect(invoiceLink).toBeVisible({ timeout: 20000 });
  await invoiceLink.click();

  // 账单详情抽屉打开后，点抽屉里的「退款」进入退款弹窗
  const drawer = page.locator('.t-drawer:visible').first();
  await expect(drawer).toBeVisible({ timeout: 20000 });
  await drawer.getByRole('button', { name: '退款' }).first().click();

  const dialog = page.locator('.t-dialog:visible').filter({ hasText: '账单退款' }).first();
  await expect(dialog).toBeVisible({ timeout: 20000 });
  return dialog;
}

test.describe('账单退款 · 退款方式可选性', () => {
  test('余额支付账单：退回余额可选，原路退款禁用并显示原因', async ({ page }) => {
    await mockAdminApi(page, {
      can_balance: true,
      can_original: false,
      blocked_reason: '',
      original_blocked_reason: '该账单以余额支付，没有第三方交易可原路退回，请使用「退回余额」',
    });

    const dialog = await openInvoiceRefundDialog(page);

    const balanceRadio = dialog.locator('.t-radio', { hasText: '退回余额' }).first();
    const originalRadio = dialog.locator('.t-radio', { hasText: '原路退款' }).first();

    await expect(balanceRadio).toBeVisible();
    // 原路退款不可选，且原因说明可见
    await expect(originalRadio).toHaveClass(/t-is-disabled/);
    await expect(dialog.locator('.refund-method-hint')).toContainText('余额支付');
  });

  test('支付宝支付账单：原路退款可选', async ({ page }) => {
    await mockAdminApi(page, {
      can_balance: true,
      can_original: true,
      blocked_reason: '',
      original_blocked_reason: '',
    });

    const dialog = await openInvoiceRefundDialog(page);
    const originalRadio = dialog.locator('.t-radio', { hasText: '原路退款' }).first();

    await expect(originalRadio).not.toHaveClass(/t-is-disabled/);
    await expect(dialog.locator('.refund-method-hint')).toHaveCount(0);
  });
});
