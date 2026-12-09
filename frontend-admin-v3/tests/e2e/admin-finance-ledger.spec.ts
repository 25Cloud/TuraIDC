import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 财务台账与产品收入报表的入口回归。
 *
 * 这两个页面的后端接口（`/v2/admin/finance/ledger*`、`/v2/admin/finance/product-income-summary`）
 * 早在管理端上线前就存在，但前端一直没有入口：台账只有客户端控制台的"我的余额流水"在用，
 * 产品收入则是一个 hidden 的重定向壳指到 `/admin/services`。本文件锁住三件事：
 *
 *  1. 两个页面都能从侧栏进得去（路由不再是重定向/隐藏）；
 *  2. 台账页把列表、汇总、四种口径的页签都渲染出来，金额按收支方向带符号；
 *  3. 报表页把新购/续费/合计三段汇总与商品明细渲染出来。
 *
 * mock 只覆盖这两个页面用到的接口，其余一律返回空列表，避免其它请求把页面拖进错误态。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-finance', nickname: '财务回归', permissions: ['*'] },
  features: { auto_refund: false },
};

const LEDGER_ROWS = [
  {
    id: 11,
    ledger_id: 11,
    event_type: 'invoice_payment',
    event_type_label: '账单支付',
    direction: 'out',
    change_amount: '-120.00',
    amount: '120.00',
    balance_after: '880.00',
    occurred_at: '2026-12-01 10:00:00',
    created_at: '2026-12-01 10:00:00',
    remark: '购买香港CN2',
    business_scene: 'purchase',
    business_scene_label: '购买',
    display: { subtitle: '购买香港CN2', scene_label: '购买', badge_type: 'danger' },
    user: { id: 7, email: 'buyer@example.test', nickname: '买家甲' },
    invoice: { id: 33, invoice_no: 'INV-20261201-1' },
  },
  {
    id: 12,
    ledger_id: 12,
    event_type: 'recharge',
    event_type_label: '充值到账',
    direction: 'in',
    change_amount: '500.00',
    amount: '500.00',
    balance_after: '1000.00',
    occurred_at: '2026-12-02 09:30:00',
    created_at: '2026-12-02 09:30:00',
    remark: '支付宝充值',
    business_scene: 'recharge',
    business_scene_label: '充值',
    display: { subtitle: '资金已入账', scene_label: '充值', badge_type: 'success' },
    user: { id: 8, email: 'payer@example.test', nickname: '充值乙' },
    invoice: null,
  },
];

const LEDGER_DETAIL = {
  ...LEDGER_ROWS[0],
  audit: {
    source_chain: [
      {
        key: 'order',
        label: '来源订单',
        no: 'ORD-20261201-1',
        status_label: '已完成',
        occurred_at: '2026-12-01 09:59:00',
      },
      { key: 'ledger', label: '资金台账', no: 'LEDGER-11', status_label: '已入账', occurred_at: '2026-12-01 10:00:00' },
    ],
    status_timeline: [
      {
        key: 'invoice',
        label: '账单状态',
        status_label: '已支付',
        occurred_at: '2026-12-01 10:00:00',
        source: 'INV-20261201-1',
      },
    ],
    audit_logs: [
      {
        id: 1,
        created_at: '2026-12-01 10:00:00',
        operator_name: '财务甲',
        action: 'invoice.paid',
        summary: 'invoice_id: 33',
      },
    ],
    payment_callbacks: [
      {
        id: 2,
        received_at: '2026-12-01 10:00:00',
        callback_type: 'payment',
        gateway_trade_no: 'ALI-7788',
        is_verified: 1,
      },
    ],
    trace_links: [] as Array<Record<string, unknown>>,
  },
};

const PRODUCT_INCOME = {
  start_date: '2026-12-01',
  end_date: '2026-12-31',
  summary: {
    new_income: '3000.00',
    new_quantity: 6,
    renew_income: '1200.00',
    renew_quantity: 4,
    total_amount: '4200.00',
    total_quantity: 10,
  },
  list: [
    {
      product_id: 21,
      product_name: '香港CN2 · 2核2G',
      product_type: 'vps',
      new_income: '3000.00',
      new_quantity: 6,
      renew_income: '1200.00',
      renew_quantity: 4,
      total_amount: '4200.00',
      total_quantity: 10,
    },
  ],
};

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'finance-ledger-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.endsWith('/finance/ledger/summary')) {
      return ok({
        cash_balance: '1000.00',
        total_in: '500.00',
        total_out: '120.00',
        total_count: 2,
        recharge_in: '500.00',
        invoice_payment_out: '120.00',
        refund_in: '0.00',
        manual_adjust_out: '0.00',
      });
    }

    if (/\/finance\/ledger\/\d+$/.test(pathname)) return ok(LEDGER_DETAIL);

    if (pathname.endsWith('/finance/ledger')) {
      return ok({ list: LEDGER_ROWS, total: LEDGER_ROWS.length, page: 1, page_size: 20 });
    }

    if (pathname.endsWith('/finance/product-income-summary')) return ok(PRODUCT_INCOME);

    if (pathname.endsWith('/finance/annual-revenue-summary')) {
      return ok({
        start_date: '2026-01-01',
        end_date: '2026-12-31',
        summary: { total_amount: '42000.00', total_quantity: 100, total_invoices: 88 },
        list: Array.from({ length: 12 }, (_, index) => ({
          month: `2026-${String(index + 1).padStart(2, '0')}`,
          amount: index === 11 ? '4200.00' : '0.00',
          quantity: index === 11 ? 10 : 0,
          invoice_count: index === 11 ? 8 : 0,
        })),
      });
    }

    if (pathname.endsWith('/finance/revenue-ranking')) {
      return ok({
        start_date: '2026-12-01',
        end_date: '2026-12-31',
        summary: { total_amount: '4200.00', total_invoices: 10, customer_count: 2 },
        list: [
          {
            user_id: 7,
            display_name: '买家甲',
            email: 'b***@example.test',
            total_amount: '3200.00',
            invoice_count: 7,
            last_paid_at: '2026-12-05 10:00:00',
          },
          {
            user_id: 8,
            display_name: '充值乙',
            email: 'p***@example.test',
            total_amount: '1000.00',
            invoice_count: 3,
            last_paid_at: '2026-12-03 09:00:00',
          },
        ],
      });
    }

    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

test.describe('财务台账与产品收入', () => {
  test.beforeEach(async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
  });

  test('资金流水页渲染汇总与四种口径，金额按方向带符号', async ({ page }) => {
    await page.goto('/admin/finance/ledger');
    await expect(page.locator('.finance-ledger-page')).toBeVisible({ timeout: 20_000 });

    // 汇总条四张卡：期间总收入 / 总支出 / 其中充值 / 流水笔数
    const summary = page.locator('.ledger-summary');
    await expect(summary).toContainText('500.00');
    await expect(summary).toContainText('120.00');
    await expect(summary).toContainText('2');

    // 页签：全部 / 账单 / 余额 / 充值 / 调账
    const tabs = page.locator('.ledger-tabs .t-tabs__nav-item');
    await expect(tabs).toHaveCount(5);
    await expect(tabs.nth(0)).toContainText('全部');
    await expect(tabs.nth(4)).toContainText('调账');

    // 桌面走表格、移动端走卡片：两套都要能看出收支方向，不能都显示成正数
    const container = page.locator(
      (await page.locator('.finance-ledger-page .t-table').count()) > 0
        ? '.finance-ledger-page .t-table'
        : '.finance-ledger-page .ledger-mobile-stack',
    );
    await expect(container).toContainText('账单支付');
    await expect(container).toContainText('120.00');
    await expect(container).toContainText('-');
    await expect(container).toContainText('500.00');
    await expect(container).toContainText('+');
  });

  test('资金流水详情抽屉展示链路与审计两个面板', async ({ page }) => {
    await page.goto('/admin/finance/ledger');
    await expect(page.locator('.finance-ledger-page')).toBeVisible({ timeout: 20_000 });

    const firstRow = page.locator('.finance-ledger-page .t-table tbody tr').first();
    if ((await firstRow.count()) > 0) {
      await firstRow.getByText('详情').click();
    } else {
      // 移动端是卡片布局，详情入口在「...」下拉里
      await page
        .locator('.finance-ledger-page .mobile-record-card')
        .first()
        .locator('.mobile-record-card__more')
        .click();
      await page.locator('.t-dropdown__menu').getByText('查看详情').click();
    }
    const drawer = page.locator('.t-drawer').filter({ hasText: '资金流水详情' });
    await expect(drawer).toBeVisible();
    await expect(drawer).toContainText('资金流水详情');

    // 默认落在基本信息
    await expect(drawer).toContainText('变动后余额');

    await drawer.getByText('链路与时间线', { exact: true }).click();
    await expect(drawer).toContainText('来源订单');
    await expect(drawer).toContainText('INV-20261201-1');

    await drawer.getByText('审计与回调', { exact: true }).click();
    await expect(drawer).toContainText('财务甲');
    await expect(drawer).toContainText('ALI-7788');
  });

  test('产品收入页渲染三段汇总与商品明细', async ({ page }) => {
    await page.goto('/admin/finance/product-income');
    await expect(page.locator('.finance-product-income-page')).toBeVisible({ timeout: 20_000 });

    const summary = page.locator('.income-summary');
    await expect(summary).toContainText('3000.00');
    await expect(summary).toContainText('1200.00');
    await expect(summary).toContainText('4200.00');

    const table = page.locator('.finance-product-income-page .t-table');
    await expect(table).toContainText('香港CN2 · 2核2G');
    await expect(table).toContainText('4200.00');
  });

  test('侧栏财务分组同时出现资金流水与经营报表入口', async ({ page }) => {
    await page.goto('/admin/dashboard');
    const nav = page.locator('nav');
    await expect(nav).toContainText('资金流水', { timeout: 20_000 });
    await expect(nav).toContainText('经营报表');
  });
  test('经营报表三张在同一页内切换，URL 跟着变', async ({ page }) => {
    await page.goto('/admin/finance/product-income');
    await expect(page.locator('.finance-reports-page')).toBeVisible({ timeout: 20_000 });

    const tabs = page.locator('.finance-reports-page .t-tabs__nav-item');
    await expect(tabs).toHaveCount(3);

    await tabs.nth(1).click();
    await expect(page).toHaveURL(/\/admin\/finance\/annual-revenue/);
    await expect(page.locator('.finance-annual-revenue-page')).toBeVisible();
    await expect(page.locator('.annual-summary')).toContainText('42000.00');

    await tabs.nth(2).click();
    await expect(page).toHaveURL(/\/admin\/finance\/revenue-ranking/);
    await expect(page.locator('.finance-revenue-ranking-page')).toBeVisible();
    const rankingTable = page.locator('.finance-revenue-ranking-page .t-table');
    await expect(rankingTable).toContainText('买家甲');
    await expect(rankingTable).toContainText('3200.00');
  });
});
