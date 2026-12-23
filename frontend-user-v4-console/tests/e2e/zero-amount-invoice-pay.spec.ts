import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 零元账单的支付入口回归。
 *
 * 站点没有任何 0 元商品，但免费领取（pay_type=free）等场景仍可能产生 0 元账单。
 * 此前详情页对 0 元账单只渲染一个禁用的「零元账单无需操作」按钮，客户没有任何
 * 入口把它付掉：账单停在待支付，5 分钟支付窗口过期后被当超时未付取消。
 * 修复：0 元账单给可点的「确认支付（零元账单）」按钮，走 pay/balance（后端对
 * 金额 <= 0 的账单走 settleZeroAmountInvoice：不建支付单、不动余额）。
 */

const INVOICE_ID = 812345;

function invoiceDetail(status: number) {
  return {
    invoice: {
      id: INVOICE_ID,
      basic: {
        invoice_no: 'INV-ZERO-E2E-001',
        type: 'new',
        type_label: '新购',
        status,
        billing_cycle: 'free',
        quantity: 1,
        due_date: '2026-12-30 20:00:00',
      },
      display: {
        product_display_name: '免费领取测试商品',
        combined_display_name: '免费领取测试商品',
      },
      financial: {
        amount: '0.00',
        discount: '0.00',
        paid_amount: status === 1 ? '0.00' : '0.00',
        payable_amount: status === 1 ? '0.00' : '0.00',
        paid_at: status === 1 ? '2026-12-23 20:35:00' : null,
      },
      timestamps: { created_at: '2026-12-23 20:34:32', updated_at: '2026-12-23 20:34:32' },
      payment_options: {
        pay_methods:
          status === 1
            ? []
            : [{ key: 'free', name: '确认支付', label: '零元账单', option_key: 'free' }],
        payment_security: {
          can_pay: status !== 1,
          session_token: status === 1 ? '' : 'zero-pay-session-token',
          expires_at: '2026-12-23 20:39:32',
        },
        can_cancel: status !== 1,
      },
      items: [],
    },
  };
}

interface MockHandle {
  balancePosts: Array<Record<string, unknown>>;
}

async function mockInvoiceApi(page: Page): Promise<MockHandle> {
  const handle: MockHandle = { balancePosts: [] };

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'zero-invoice-e2e-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok({ id: 1017, name: 'e2e用户', nickname: 'e2e用户', email: 'e2e@example.com', cash_balance: '0.00' });
    }

    if (url.pathname.endsWith(`/invoices/${INVOICE_ID}/pay/balance`) && method === 'POST') {
      const payload = route.request().postDataJSON() as Record<string, unknown>;
      handle.balancePosts.push(payload);
      return ok({ gateway: 'balance', amount: '0.00', invoice: invoiceDetail(1).invoice });
    }

    if (url.pathname.endsWith(`/invoices/${INVOICE_ID}`) && method === 'GET') {
      return ok(invoiceDetail(handle.balancePosts.length > 0 ? 1 : 0));
    }

    return ok({});
  });

  await page.route('**/api/v2/site/**', async (route) => {
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) });
  });

  return handle;
}

test('零元账单给可点击的确认支付按钮，点后调用余额收口接口', async ({ page }) => {
  const handle = await mockInvoiceApi(page);

  await page.goto(`/client/invoices/${INVOICE_ID}/pay`, { waitUntil: 'domcontentloaded' });

  const confirm = page.getByRole('button', { name: '确认支付（零元账单）' });
  await expect(confirm).toBeVisible();
  await expect(confirm).toBeEnabled();

  // 旧实现里这里是禁用的「零元账单无需操作」按钮，客户根本点不了
  await expect(page.getByRole('button', { name: '零元账单无需操作' })).toHaveCount(0);

  await confirm.click();

  await expect.poll(() => handle.balancePosts.length).toBe(1);
  expect(handle.balancePosts[0]).toMatchObject({ payment_session_token: 'zero-pay-session-token' });
});
