import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 账单支付页响应式 / 视觉回归（Arco 模板）。
 *
 * 钉住四件事：
 *  1) 支付方式卡片按可用宽度自动分栏：宽屏 4 列铺满、平板 3 列、手机单列（旧实现固定 200px 宽，右侧大片留白）；
 *  2) 余额抵扣区标题 / 上限与勾选项分层，展开明细有分隔线；支付方式按钮保留可访问名（aria-label）；
 *  3) 续费「支付后处理」步骤在 flex 排布下仍显示序号且不溢出；
 *  4) 各宽度下端页面无横向溢出。
 *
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

function invoiceDetail(type: 'new' | 'renew' = 'new') {
  return {
    invoice: {
      id: INVOICE_ID,
      basic: {
        invoice_no: 'INV-ARCO-RESP-001',
        type,
        type_label: type === 'renew' ? '续费' : '新购',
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
      service:
        type === 'renew' ? { id: 9527, name: '香港 CN2 云服务器', status: 1, expires_at: '2027-02-15 23:59:59' } : null,
      configuration: {
        config_snapshot: { cpu: 4, memory: 8192, system_disk_size: 160, bw: 30 },
        config_pricing_snapshot: { items: [{ field: 'cpu', label: 'CPU', value: '4', value_label: '4 核' }] },
      },
      payment_chain: { payment_summary: null as Record<string, unknown> | null },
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
            key: 'unionpay',
            option_key: 'epay:unionpay',
            name: '云闪付',
            label: '银联二维码',
            payment_type: 'unionpay',
            icon: 'unionpay',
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
          session_token: 'arco-resp-session-token',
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

async function gotoPayPage(page: Page, width: number, height: number, type: 'new' | 'renew' = 'new') {
  await page.setViewportSize({ width, height });
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'invoice-pay-arco-responsive-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
    if (url.pathname.endsWith('/auth/info')) return ok(USER_INFO);
    if (url.pathname.endsWith('/notifications/unread-count')) return ok({ count: 0 });
    if (url.pathname.endsWith('/notifications/feed')) return ok({ list: [], unread_count: 0 });
    if (url.pathname.endsWith(`/invoices/${INVOICE_ID}`)) return ok(invoiceDetail(type));
    return ok({});
  });
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
  );
  await page.goto(`/client/invoices/${INVOICE_ID}/pay`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.invoice-pay-page .pay-shell')).toBeVisible();
  await expect(page.locator('.pay-method-card')).toHaveCount(4);
}

const columnCount = async (page: Page, selector: string) =>
  page
    .locator(selector)
    .first()
    .evaluate((el) => {
      if (!(el instanceof HTMLElement)) return 0;
      const template = getComputedStyle(el).gridTemplateColumns.trim();
      return template
        ? template.split(' ').filter((track) => track !== '0px' && Number.parseFloat(track) > 0).length
        : 0;
    });

async function expectNoHorizontalOverflow(page: Page) {
  const metrics = await page.evaluate(() => ({
    viewport: window.innerWidth,
    doc: document.documentElement.scrollWidth,
  }));
  expect(metrics.doc).toBeLessThanOrEqual(metrics.viewport);
}

test.describe('账单支付页响应式（Arco）', () => {
  test('1440 宽屏支付方式 4 列铺满，抵扣区标题分层且保留可访问名', async ({ page }) => {
    await gotoPayPage(page, 1440, 900);

    expect(await columnCount(page, '.pay-method-list')).toBe(4);
    // 4 张卡等宽并铺满列表宽度（不再固定 200px 留出右侧空白）
    const fills = await page.evaluate(() => {
      const list = document.querySelector('.pay-method-list');
      if (!(list instanceof HTMLElement)) return null;
      const cards = Array.from(list.querySelectorAll('.pay-method-card')).map((el) => el.getBoundingClientRect());
      return {
        listWidth: list.getBoundingClientRect().width,
        cardsRight: Math.max(...cards.map((r) => r.right)),
        listRight: list.getBoundingClientRect().right,
      };
    });
    expect(fills).not.toBeNull();
    expect(Math.abs((fills?.listRight ?? 0) - (fills?.cardsRight ?? 0))).toBeLessThanOrEqual(2);

    // 支付方式按钮的可访问名只含渠道名（说明进 aria-label 之外的可见第二行）
    await expect(
      page.locator('.invoice-pay-page').getByRole('button', { name: '支付宝', exact: true }),
    ).toHaveAttribute('aria-pressed', 'true');
    await expect(
      page.locator('.invoice-pay-page').getByRole('button', { name: '账户余额', exact: true }),
    ).toBeVisible();

    // 余额抵扣：标题 / 上限在 __head 行，勾选项在下方
    const head = page.locator('.deduction-panel__head');
    await expect(head).toContainText('余额抵扣');
    await expect(head).toContainText('最多可抵扣');
    await expect(page.locator('.deduction-panel')).toHaveCSS('display', 'grid');
    await expectNoHorizontalOverflow(page);
  });

  test('1024 平板 3 列、768 3 列、390 手机单列且无横向溢出', async ({ page }) => {
    await gotoPayPage(page, 1024, 900);
    expect(await columnCount(page, '.pay-method-list')).toBe(3);
    await expectNoHorizontalOverflow(page);

    await gotoPayPage(page, 768, 1024);
    expect(await columnCount(page, '.pay-method-list')).toBe(3);
    await expectNoHorizontalOverflow(page);

    await gotoPayPage(page, 390, 844);
    expect(await columnCount(page, '.pay-method-list')).toBe(1);
    await expectNoHorizontalOverflow(page);
    const outside = await page.evaluate(() => {
      const vw = window.innerWidth;
      return Array.from(document.querySelectorAll('.pay-panel, .pay-method-card, .pay-actions .arco-btn')).filter(
        (el) => {
          const rect = el.getBoundingClientRect();
          return rect.left < -1 || rect.right > vw + 1;
        },
      ).length;
    });
    expect(outside).toBe(0);
  });

  test('续费步骤保留 1/2/3 序号，抵扣展开明细有分隔线且整页不溢出', async ({ page }) => {
    await gotoPayPage(page, 390, 844, 'renew');
    await expect(page.locator('.renew-steps li')).toHaveCount(3);
    const counters = await page
      .locator('.renew-steps li')
      .evaluateAll((items) => items.map((el) => getComputedStyle(el, '::before').content));
    // 计算样式返回未求值的计数器表达式；内容为 counter(renew-step) 加序号点，且列表自身不再绘制 marker
    expect(counters).toHaveLength(3);
    expect(counters.every((value) => value.includes('counter(renew-step)'))).toBe(true);
    await expect(page.locator('.renew-steps')).toHaveCSS('list-style-type', 'none');

    await page.getByText('支付宝支付时使用余额抵扣').click();
    const summary = page.locator('.deduction-summary');
    await expect(summary).toBeVisible();
    await expect(summary).toHaveCSS('border-top-style', 'solid');
    await expect(summary).toContainText('预计抵扣 ¥66.50');
    await expect(summary).toContainText('支付宝待付 ¥1721.50');
    await expectNoHorizontalOverflow(page);
  });
});
