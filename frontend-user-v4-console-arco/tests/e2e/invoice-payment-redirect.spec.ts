import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 支付成功后的自动去向（Arco 控制台，与 TDesign 模板保持同一行为）。
 *
 * 新购商品支付成功后应直接进入刚开通实例的服务控制台（/client/services/:id），
 * 而不是被 loadDetail 抢回账单列表。实例由队列异步创建时，需退避轮询账单详情
 * 与关联订单，拿到真实实例 ID 后再跳，超时才回实例列表并提示。
 * 续费账单回到原实例；充值等非商品账单不得进入实例页。
 */

const USER_INFO = {
  id: 1017,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  cash_balance: '200.00',
};

const BALANCE_METHOD = { key: 'balance', option_key: 'balance', name: '余额支付', label: '账户余额' };

interface Scenario {
  id: number;
  invoiceNo: string;
  type: string;
  typeLabel: string;
  orderId?: number;
  serviceId?: number;
  // 支付成功后第 N 次（含首次加载）账单详情才返回实例 ID，用于模拟异步开通。
  serviceIdFromDetailCall?: number;
  delayedServiceId?: number;
  // 订单详情里 service.instance_id；用于验证账单详情不暴露 ID 时的订单轮询路径。
  orderInstanceId?: number;
  // 支付响应 invoice 自带的实例 ID（模拟已同步完成开通）。
  payServiceId?: number;
}

interface MockState {
  payPosts: Array<Record<string, unknown>>;
  detailCalls: number;
  orderCalls: number;
  servicePaths: string[];
}

function futureLocalDateTime(minutes: number): string {
  const date = new Date(Date.now() + minutes * 60_000);
  const pad = (value: number) => String(value).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
}

function buildDetailPayload(scenario: Scenario, paid: boolean, serviceId: number) {
  return {
    invoice: {
      id: scenario.id,
      basic: {
        invoice_no: scenario.invoiceNo,
        type: scenario.type,
        type_label: scenario.typeLabel,
        status: paid ? 1 : 0,
        billing_cycle: 'monthly',
        quantity: 1,
        due_date: '2027-01-08 23:59:59',
      },
      display: {
        product_display_name: '香港 CN2 云服务器',
        combined_display_name: '香港 CN2 云服务器',
      },
      financial: {
        amount: '120.50',
        discount: '0.00',
        paid_amount: paid ? '120.50' : '0.00',
        payable_amount: paid ? '0.00' : '120.50',
        paid_at: paid ? '2027-01-01 23:10:00' : null,
      },
      order: scenario.orderId
        ? {
            id: scenario.orderId,
            order_no: `ORD-E2E-${scenario.orderId}`,
            type: scenario.type,
            status: paid ? 1 : 0,
          }
        : null,
      product: { id: 301, name: '香港 CN2 云服务器' },
      service: serviceId
        ? { id: serviceId, name: '香港实例', status: 1, expires_at: futureLocalDateTime(60 * 24 * 30) }
        : null,
      payment_options: {
        service_id: serviceId,
        pay_methods: paid ? [] : [BALANCE_METHOD],
        payment_security: {
          can_pay: !paid,
          session_token: paid ? '' : 'invoice-pay-session-token',
          expires_at: futureLocalDateTime(30),
        },
        can_cancel: !paid,
      },
      items: [] as Array<Record<string, unknown>>,
    },
  };
}

/** 余额支付接口返回的 invoice 是后端 clientDetail 的扁平结构，不是详情接口的嵌套结构。 */
function buildPaidInvoiceResponse(scenario: Scenario) {
  const serviceId = scenario.payServiceId ?? 0;
  return {
    id: scenario.id,
    invoice_no: scenario.invoiceNo,
    type: scenario.type,
    type_label: scenario.typeLabel,
    status: 1,
    amount: '120.50',
    discount: '0.00',
    paid_amount: '120.50',
    payable_amount: '0.00',
    billing_cycle: 'monthly',
    quantity: 1,
    product_display_name: '香港 CN2 云服务器',
    combined_display_name: '香港 CN2 云服务器',
    service_id: serviceId,
    service: serviceId ? { id: serviceId, name: '香港实例', status: 1 } : null,
    order: scenario.orderId
      ? {
          id: scenario.orderId,
          order_no: `ORD-E2E-${scenario.orderId}`,
          type: scenario.type,
          status: 1,
          service_id: serviceId,
        }
      : null,
    payment_security: { can_pay: false },
  };
}

async function mockInvoiceApi(page: Page, scenario: Scenario): Promise<MockState> {
  const state: MockState = { payPosts: [], detailCalls: 0, orderCalls: 0, servicePaths: [] };

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'invoice-payment-redirect-e2e-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok(USER_INFO);
    }
    if (url.pathname.endsWith('/notifications/unread-count')) {
      return ok({ count: 0 });
    }
    if (url.pathname.endsWith('/notifications/feed')) {
      return ok({ list: [], unread_count: 0 });
    }
    if (url.pathname.endsWith(`/invoices/${scenario.id}/pay/balance`) && method === 'POST') {
      state.payPosts.push(route.request().postDataJSON() as Record<string, unknown>);
      return ok({
        gateway: 'balance',
        amount: '120.50',
        cash_balance: '79.50',
        invoice: buildPaidInvoiceResponse(scenario),
      });
    }
    if (url.pathname.endsWith(`/invoices/${scenario.id}`) && method === 'GET') {
      state.detailCalls += 1;
      const paid = state.payPosts.length > 0;
      let serviceId = scenario.serviceId ?? 0;
      if (paid && scenario.serviceIdFromDetailCall && state.detailCalls >= scenario.serviceIdFromDetailCall) {
        serviceId = scenario.delayedServiceId ?? serviceId;
      }
      return ok(buildDetailPayload(scenario, paid, serviceId));
    }
    if (scenario.orderId && url.pathname.endsWith(`/orders/${scenario.orderId}`) && method === 'GET') {
      state.orderCalls += 1;
      return ok({
        id: scenario.orderId,
        order_no: `ORD-E2E-${scenario.orderId}`,
        type: scenario.type,
        status: state.payPosts.length > 0 ? 1 : 0,
        service: scenario.orderInstanceId
          ? { instance_id: scenario.orderInstanceId, hostname: 'e2e.example.com' }
          : null,
      });
    }
    if (url.pathname.includes('/services/')) {
      state.servicePaths.push(url.pathname);
      return ok({});
    }
    if (url.pathname.endsWith('/invoices/summary')) {
      return ok({ total: 0, unpaid: 0, paid: 0, overdue: 0, unpaid_amount: '0.00' });
    }
    if (url.pathname.endsWith('/invoices')) {
      return ok({ list: [], total: 0 });
    }

    return ok({});
  });

  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
  );

  return state;
}

async function payWithBalance(page: Page, scenario: Scenario) {
  await page.goto(`/client/invoices/${scenario.id}/pay`, { waitUntil: 'domcontentloaded' });
  const payButton = page.getByRole('button', { name: '确认余额支付', exact: true });
  await expect(payButton).toBeVisible();
  await expect(payButton).toBeEnabled();
  await payButton.click();

  const dialog = page.locator('.arco-modal').filter({ hasText: '确认使用账户余额支付' });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('button', { name: '确认支付', exact: true }).click();
}

test.describe('账单支付成功后的自动跳转', () => {
  test('新购账单余额支付成功后自动进入新购实例控制台', async ({ page }) => {
    const scenario: Scenario = {
      id: 810001,
      invoiceNo: 'INV-REDIRECT-001',
      type: 'new',
      typeLabel: '新购',
      orderId: 510001,
      serviceId: 888,
    };
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);

    await expect.poll(() => state.payPosts.length).toBe(1);
    await expect(page).toHaveURL(/\/client\/services\/888$/);
    await expect.poll(() => state.servicePaths).toContain('/api/v2/client/services/888');
    expect(state.servicePaths.some((path) => /\/services\/(?:0|null|undefined|NaN)$/.test(path))).toBe(false);
  });

  test('新购实例异步开通：后续账单详情才返回 service_id 时最终进入该实例', async ({ page }) => {
    const scenario: Scenario = {
      id: 810002,
      invoiceNo: 'INV-REDIRECT-002',
      type: 'new',
      typeLabel: '新购',
      orderId: 510002,
      serviceId: 0,
      serviceIdFromDetailCall: 3,
      delayedServiceId: 777,
    };
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);

    await expect(page).toHaveURL(/\/client\/services\/777$/);
    expect(state.detailCalls).toBeGreaterThanOrEqual(3);
    await expect.poll(() => state.servicePaths).toContain('/api/v2/client/services/777');
    expect(state.servicePaths.some((path) => /\/services\/(?:0|null|undefined|NaN)$/.test(path))).toBe(false);
  });

  test('账单详情未暴露 service_id 时，从关联订单的实例快照进入实例控制台', async ({ page }) => {
    const scenario: Scenario = {
      id: 810003,
      invoiceNo: 'INV-REDIRECT-003',
      type: 'new',
      typeLabel: '新购',
      orderId: 510003,
      serviceId: 0,
      orderInstanceId: 777,
    };
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);

    await expect(page).toHaveURL(/\/client\/services\/777$/);
    expect(state.orderCalls).toBeGreaterThanOrEqual(1);
    await expect.poll(() => state.servicePaths).toContain('/api/v2/client/services/777');
    expect(state.servicePaths.some((path) => /\/services\/(?:0|null|undefined|NaN)$/.test(path))).toBe(false);
  });

  test('充值账单支付成功后不进入实例页', async ({ page }) => {
    const scenario: Scenario = {
      id: 810004,
      invoiceNo: 'INV-RECHARGE-004',
      type: 'recharge',
      typeLabel: '充值',
      serviceId: 0,
    };
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);

    await expect(page).toHaveURL(/\/client\/invoices\/810004$/);
    await expect(page).not.toHaveURL(/\/client\/services/);
    expect(state.servicePaths).toEqual([]);
    await page.waitForTimeout(1200);
    await expect(page).not.toHaveURL(/\/client\/services/);
  });

  test('续费账单支付成功后回到原实例控制台', async ({ page }) => {
    const scenario: Scenario = {
      id: 810005,
      invoiceNo: 'INV-RENEW-005',
      type: 'renew',
      typeLabel: '续费',
      orderId: 510005,
      serviceId: 555,
      payServiceId: 555,
    };
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);

    await expect(page).toHaveURL(/\/client\/services\/555$/);
    await expect.poll(() => state.servicePaths).toContain('/api/v2/client/services/555');
  });

  test('实例开通超时：提示正在开通并回到实例列表', async ({ page }) => {
    const scenario: Scenario = {
      id: 810006,
      invoiceNo: 'INV-REDIRECT-006',
      type: 'new',
      typeLabel: '新购',
      serviceId: 0,
    };
    await page.clock.install({ time: new Date('2027-01-01T23:00:00') });
    const state = await mockInvoiceApi(page, scenario);

    await payWithBalance(page, scenario);
    await expect.poll(() => state.payPosts.length).toBe(1);

    // 实例始终没有出现：按退避间隔推进时钟，有限次轮询后应提示并回实例列表，而不是留在支付页或跳 0。
    // 提示一出现就停止推进时钟，避免假时钟把消息自动关闭掉；随后等待路由跳到实例列表。
    const notice = page.getByText('支付成功，实例正在开通，请稍候前往实例列表查看');
    for (let step = 0; step < 60; step += 1) {
      if (await notice.count()) break;
      await page.clock.runFor(500);
      await page.waitForTimeout(60);
    }

    await expect(notice).toBeVisible();
    await expect(page).toHaveURL(/\/client\/services$/);
    expect(state.servicePaths.some((path) => /\/services\/\d+/.test(path))).toBe(false);
  });
});
