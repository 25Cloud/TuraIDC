import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 账单支付页响应式回归（TDesign 模板）。
 *
 * 钉住四件事：
 *  1) 桌面宽屏（≥78rem）保持「主列 + 摘要栏」双列；
 *  2) 窄桌面 / 平板 / 手机切单列：摘要与支付卡上置并排、主信息整行铺开；
 *  3) 各宽度下端页面无横向溢出；
 *  4) 关联支付记录奇数项时末项通栏；支付方式标题区纵向排布（英文长标题不与说明互挤）。
 *
 * 页面数据由 page.route 拦截提供，结构与 ClientInvoiceDetailResource 的 `{ invoice: {...} }` 对齐。
 * 注意：两套控制台都使用内部滚动容器，window.scrollWidth 恒等于视口，必须比较 documentElement.scrollWidth。
 */
const INVOICE_ID = 812345;

const USER_INFO = {
  id: 1017,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  cash_balance: '66.50',
};

function invoiceDetail() {
  return {
    invoice: {
      id: INVOICE_ID,
      basic: {
        invoice_no: 'INV-RESP-001',
        type: 'new',
        type_label: '新购',
        status: 0,
        status_label: '待支付',
        billing_cycle: 'monthly',
        quantity: 1,
        due_date: '2027-01-08',
      },
      display: {
        product_display_name: '香港 CN2 云服务器',
        combined_display_name: '香港 CN2 云服务器 · 4核8G / 160G SSD / 30Mbps 优化带宽 / 月付',
      },
      financial: { amount: '1888.00', discount: '100.00', paid_amount: '0.00', payable_amount: '1788.00' },
      configuration: {
        config_snapshot: { cpu: 4, memory: 8192, system_disk_size: 160, bw: 30 },
        config_pricing_snapshot: { items: [{ field: 'cpu', label: 'CPU', value: '4', value_label: '4 核' }] },
      },
      payment_chain: {
        payment_summary: {
          gateway_label: '支付宝',
          status: 0,
          payment_no: 'PAY-RESP-2027010122001401234567',
          trade_no: '202701012200140123456789012345',
          amount: '1788.00',
        },
      },
      payment_options: {
        pay_methods: [
          {
            key: 'alipay',
            option_key: 'epay:alipay',
            name: '支付宝',
            label: '推荐使用',
            payment_type: 'alipay',
            icon: 'alipay',
          },
          {
            key: 'wxpay',
            option_key: 'epay:wxpay',
            name: '微信支付',
            label: '扫码支付',
            payment_type: 'wxpay',
            icon: 'wxpay',
          },
          {
            key: 'balance',
            option_key: 'balance',
            name: '账户余额',
            label: '余额支付',
            payment_type: 'balance',
            icon: 'wallet',
          },
        ],
        payment_security: {
          can_pay: true,
          session_token: 'resp-session-token',
          expires_at: new Date(Date.now() + 15 * 60 * 1000).toISOString(),
        },
        can_cancel: true,
      },
      items: [] as unknown[],
      logs: [] as unknown[],
      timestamps: { created_at: '2027-01-01 22:30:12', updated_at: '2027-01-01 22:30:12' },
    },
  };
}

async function mockInvoiceApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'invoice-pay-responsive-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return ok(USER_INFO);
    if (url.pathname.endsWith('/notifications/unread-count')) return ok({ count: 0 });
    if (url.pathname.endsWith('/notifications/feed')) return ok({ list: [], unread_count: 0 });
    if (url.pathname.endsWith(`/invoices/${INVOICE_ID}`)) return ok(invoiceDetail());
    return ok({});
  });

  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
  );
}

async function gotoPayPage(page: Page, width: number, height: number) {
  await page.setViewportSize({ width, height });
  await mockInvoiceApi(page);
  await page.goto(`/client/invoices/${INVOICE_ID}/pay`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.invoice-pay-page .pay-shell')).toBeVisible();
  await expect(page.locator('.pay-method-card')).toHaveCount(3);
}

const css = (page: Page, selector: string, prop: string) =>
  page
    .locator(selector)
    .first()
    .evaluate((el, property) => getComputedStyle(el).getPropertyValue(property), prop);

const tracks = async (page: Page, selector: string) =>
  (await css(page, selector, 'grid-template-columns')).split(' ').filter(Boolean);

async function expectNoHorizontalOverflow(page: Page) {
  const metrics = await page.evaluate(() => ({
    viewport: window.innerWidth,
    doc: document.documentElement.scrollWidth,
  }));
  expect(metrics.doc).toBeLessThanOrEqual(metrics.viewport);
}

test.describe('账单支付页响应式（TDesign）', () => {
  test('1440 宽屏保持双列，支付记录奇数项末项通栏', async ({ page }) => {
    await gotoPayPage(page, 1440, 900);

    expect((await tracks(page, '.pay-shell')).length).toBeGreaterThanOrEqual(2);
    // 摘要内「待支付」类目多、内容窄，标题与说明纵向排布后英文长标题不再互相折行
    await expect(page.locator('.pay-work-head')).toHaveCSS('flex-direction', 'column');
    await expectNoHorizontalOverflow(page);

    const span = await page.evaluate(() => {
      const grid = document.querySelector('.payment-record-grid');
      if (!(grid instanceof HTMLElement)) return null;
      const items = Array.from(grid.children).filter((el): el is HTMLElement => el instanceof HTMLElement);
      const last = items[items.length - 1].getBoundingClientRect();
      const outer = grid.getBoundingClientRect();
      return { count: items.length, lastWidth: last.width, innerWidth: outer.width - 2 };
    });
    expect(span).not.toBeNull();
    // 固定 5 项（无抵扣时）：末项通栏，不应在右下角露出空的网格底色
    expect(span?.count).toBe(5);
    expect(Math.abs((span?.lastWidth ?? 0) - (span?.innerWidth ?? 0))).toBeLessThanOrEqual(2);
  });

  test('1024 窄桌面切单列：摘要与支付卡上置并排，主信息整行', async ({ page }) => {
    await gotoPayPage(page, 1024, 900);

    expect(await tracks(page, '.pay-shell')).toHaveLength(1);
    await expect(page.locator('.invoice-summary-column')).toHaveCSS('position', 'static');
    expect((await tracks(page, '.invoice-summary-column')).length).toBeGreaterThanOrEqual(2);

    // 摘要与支付卡在视觉上位于主列之前（order: -1），且两张卡顶边对齐
    const layout = await page.evaluate(() => {
      const summary = document.querySelector('.invoice-summary-card')?.getBoundingClientRect();
      const work = document.querySelector('.pay-work-card')?.getBoundingClientRect();
      const main = document.querySelector('.order-info-card')?.getBoundingClientRect();
      if (!summary || !work || !main) return null;
      return { summaryTop: summary.top, workTop: work.top, summaryBottom: summary.bottom, mainTop: main.top };
    });
    expect(layout).not.toBeNull();
    expect(Math.abs((layout?.summaryTop ?? 0) - (layout?.workTop ?? 0))).toBeLessThanOrEqual(2);
    expect(layout?.summaryBottom ?? 0).toBeLessThanOrEqual(layout?.mainTop ?? 0);
    await expectNoHorizontalOverflow(page);
  });

  test('768 平板单列且无横向溢出', async ({ page }) => {
    await gotoPayPage(page, 768, 1024);

    expect(await tracks(page, '.pay-shell')).toHaveLength(1);
    await expect(page.locator('.invoice-summary-column')).toHaveCSS('position', 'static');
    await expectNoHorizontalOverflow(page);
  });

  test('390 手机纵向堆叠，无元素越出视口', async ({ page }) => {
    await gotoPayPage(page, 390, 844);

    expect(await tracks(page, '.pay-shell')).toHaveLength(1);
    expect(await tracks(page, '.invoice-summary-column')).toHaveLength(1);
    await expectNoHorizontalOverflow(page);

    // 支付卡、操作按钮不得越出视口左右边界
    const outside = await page.evaluate(() => {
      const vw = window.innerWidth;
      const selectors = ['.invoice-summary-card', '.pay-work-card', '.order-info-card', '.pay-actions__primary'];
      return selectors.filter((sel) => {
        const el = document.querySelector(sel);
        if (!el) return false;
        const rect = el.getBoundingClientRect();
        return rect.left < -1 || rect.right > vw + 1;
      });
    });
    expect(outside).toEqual([]);
  });
});
