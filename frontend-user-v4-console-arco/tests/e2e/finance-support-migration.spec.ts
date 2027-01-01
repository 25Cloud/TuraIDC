import { Buffer } from 'node:buffer';

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, USER_INFO } from './helpers/serviceList';

const ORDER = { id: 19, order_no: 'ORDER-EXAMPLE', type: 'new', status: 0 };
const UNPAID = {
  id: 41,
  invoice_no: 'INV-EXAMPLE-41',
  type: 'new',
  type_label: '新购',
  status: 0,
  amount: '120.50',
  paid_amount: '0.00',
  order: ORDER,
};
const PAID = { ...UNPAID, id: 42, invoice_no: 'INV-EXAMPLE-42', status: 1, paid_amount: '120.50' };

const ATTACHMENT = { path: 'tickets/example.png', url: '/__e2e__/ticket.png' };
const IMAGE = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+Xf9sAAAAASUVORK5CYII=',
  'base64',
);
const CONSOLE_FONT = /Helvetica Neue.*Microsoft YaHei UI/i;
const WHITE = 'rgb(255, 255, 255)';
const LIGHT_ACCENT = 'rgb(0, 82, 217)';
const LIGHT_WORKSPACE = 'rgb(242, 244, 248)';

async function preparePage(page: Page) {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await mockServicesApi(page);
  await page.route('**/api/v2/site/**', (route) => route.fulfill({ json: { code: 0, data: {} } }));
  return errors;
}

async function expectNoHorizontalOverflow(page: Page) {
  const widths = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    root: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
  }));
  expect(widths.root, '页面不得横向溢出').toBeLessThanOrEqual(widths.viewport);
  expect(widths.body, '正文不得横向溢出').toBeLessThanOrEqual(widths.viewport);
  const layout = page.locator('#main-content .turaidc-console-arco-layout');
  const overflow = await layout.evaluate((element) => element.scrollWidth - element.clientWidth);
  expect(overflow, '工作区不得横向溢出').toBeLessThanOrEqual(0);
}

test('账单的金额和关联订单从列表到详情保持一致，只有待付账单有付款入口', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  const invoiceWrites: string[] = [];
  await page.route('**/api/v2/client/invoices**', (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() !== 'GET') {
      invoiceWrites.push(url.pathname);
      return route.abort();
    }
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (url.pathname.endsWith('/invoices')) {
      const list = [UNPAID, PAID].filter(
        (invoice) =>
          (!url.searchParams.has('status') || url.searchParams.get('status') === String(invoice.status)) &&
          invoice.invoice_no.includes(url.searchParams.get('keyword') || ''),
      );
      return respond({ list, total: list.length });
    }
    if (url.pathname.endsWith(`/invoices/${UNPAID.id}`)) {
      return respond({
        invoice: {
          id: UNPAID.id,
          basic: {
            invoice_no: UNPAID.invoice_no,
            type: UNPAID.type,
            type_label: UNPAID.type_label,
            status: UNPAID.status,
          },
          financial: { amount: UNPAID.amount, paid_amount: UNPAID.paid_amount, payable_amount: UNPAID.amount },
          order: ORDER,
          payment_options: {
            payment_security: { can_pay: true },
            pay_methods: [{ key: 'alipay', name: '支付宝', payment_type: 'alipay' }],
          },
        },
      });
    }
    return respond({});
  });

  await page.goto('/client/invoices', { waitUntil: 'domcontentloaded' });
  const invoices = page.locator('.client-invoices');
  const table = invoices.locator('.record-table');
  const mobileList = invoices.locator('.record-mobile-list');
  const visibleList = isMobile ? mobileList : table;
  const row = (invoiceNo: string) =>
    visibleList.locator(isMobile ? 'article' : 'tbody tr').filter({ hasText: invoiceNo });
  const paidRow = row(PAID.invoice_no);
  const unpaidRow = row(UNPAID.invoice_no);
  await expect(paidRow.getByText('已支付', { exact: true })).toBeVisible();
  await expect(paidRow.getByRole('button', { name: '去支付', exact: true })).toHaveCount(0);
  await expect(unpaidRow).toContainText('¥120.50');
  await expect(unpaidRow).toContainText(ORDER.order_no);
  await expect(unpaidRow.getByRole('button', { name: '去支付', exact: true })).toBeVisible();

  const heading = page.locator('#main-content .client-page-heading');
  const title = heading.getByRole('heading', { level: 1, name: '账单记录', exact: true });
  await expect(title).toBeVisible();
  await expect(title).toHaveCSS('font-size', '16px');
  await expect(title).toHaveCSS('font-family', CONSOLE_FONT);
  await expect(heading).toHaveCSS('background-color', WHITE);
  const workspace = page.locator('#main-content .turaidc-console-arco-content-layout');
  await expect(workspace).toHaveCSS('background-color', LIGHT_WORKSPACE);
  await expect(workspace).toHaveCSS('padding-left', isMobile ? '12px' : '20px');
  await expect(heading).toHaveCSS('height', '51px');
  expect((await heading.boundingBox())!.x).toBe((await workspace.boundingBox())!.x);

  const search = page.getByRole('textbox', { name: '搜索账单号、关联订单号或充值单号', exact: true });
  const searchFrame = invoices.locator('.arco-input-wrapper').filter({ has: search });
  const pending = invoices.getByRole('button', { name: '待支付', exact: true });
  await expect(search).toHaveCSS('font-family', CONSOLE_FONT);
  await expect(search).toHaveCSS('font-size', isMobile ? '16px' : '12px');
  await expect(searchFrame).toHaveCSS('border-radius', '0px');
  await expect(invoices.locator('.record-card')).toHaveCSS('border-radius', '0px');
  await expect(pending).toHaveCSS('border-radius', '0px');
  await expect(pending).toHaveCSS('background-color', WHITE);
  await expect(pending).toHaveCSS('height', isMobile ? '44px' : '40px');
  await expect(pending).toHaveCSS('font-size', '14px');
  await expect(pending).toHaveAttribute('aria-pressed', 'false');
  await expect(invoices.locator('.record-card .record-toolbar')).toBeVisible();
  await expect(invoices.locator('.record-card .record-pagination')).toBeVisible();
  await expect(unpaidRow.getByRole('link', { name: ORDER.order_no })).toHaveAttribute('href', '/client/orders/19');
  if (isMobile) {
    await expect(table).toBeHidden();
    await expect(unpaidRow).toHaveCSS('border-radius', '0px');
    await expect
      .poll(() => searchFrame.evaluate((element) => element.getBoundingClientRect().height), '搜索框触控高度')
      .toBeGreaterThanOrEqual(44);
  } else {
    await expect(mobileList).toBeHidden();
    await expect(searchFrame).toHaveCSS('height', '32px');
    await expect(invoices.locator('.date-range')).toHaveCSS('width', '220px');
    await expect(invoices.locator('.record-toolbar .arco-select-view').first()).toHaveCSS('width', '200px');
    await expect(invoices.locator('.record-toolbar')).toHaveCSS('height', '32px');
    await expect(unpaidRow.locator('.record-money').first()).toHaveCSS('text-align', 'right');
    await expect(table.locator('.arco-table-container')).toHaveCSS('border-radius', '0px');
    await expect(table.getByRole('columnheader', { name: '状态', exact: true })).toHaveCSS('font-size', '12px');
    const cell = unpaidRow.getByRole('cell').first();
    await expect(cell).toHaveCSS('font-family', CONSOLE_FONT);
    await expect(cell).toHaveCSS('font-size', '12px');
  }
  await expectNoHorizontalOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('账单记录.png'), fullPage: true });

  if (!isMobile) {
    await page.setViewportSize({ width: 980, height: 780 });
    await expect
      .poll(
        () =>
          table.locator('.arco-table-content').evaluate((element) => {
            element.scrollLeft = element.scrollWidth;
            return element.scrollLeft;
          }),
        '窄屏仅在表格内部横向滚动',
      )
      .toBeGreaterThan(0);
    await expectNoHorizontalOverflow(page);
    await page.setViewportSize({ width: 1440, height: 900 });
  }

  await pending.click();
  await expect(pending).toHaveAttribute('aria-pressed', 'true');
  await expect(pending).toHaveCSS('border-bottom', `2px solid ${LIGHT_ACCENT}`);
  await expect(paidRow).toHaveCount(0);
  await search.fill(UNPAID.invoice_no);
  const [filterRequest] = await Promise.all([
    page.waitForRequest((request) => {
      const url = new URL(request.url());
      return url.pathname === '/api/v2/client/invoices' && url.searchParams.get('keyword') === UNPAID.invoice_no;
    }),
    search.press('Enter'),
  ]);
  expect(new URL(filterRequest.url()).searchParams.get('status')).toBe('0');
  await expectNoHorizontalOverflow(page);

  await unpaidRow.getByRole('button', { name: '查看', exact: true }).click();
  await expect(page).toHaveURL(new RegExp(`/client/invoices/${UNPAID.id}$`));
  const detail = page.locator('.invoice-detail-page');
  await expect(detail.getByText(UNPAID.invoice_no, { exact: true })).toBeVisible();
  await expect(detail.getByText('¥120.50', { exact: true }).first()).toBeVisible();
  const relatedTab = detail.locator('.arco-tabs-tab').filter({ hasText: /^关联订单$/ });
  await relatedTab.focus();
  await expect(relatedTab).toBeFocused();
  await relatedTab.press('Enter');
  await expect(relatedTab).toHaveClass(/arco-tabs-tab-active/);
  await expect(detail.getByText(ORDER.order_no, { exact: true })).toBeVisible();
  const pay = detail.getByRole('button', { name: '去支付', exact: true });
  await expect(pay).toHaveCSS('background-color', LIGHT_ACCENT);
  await expect(pay).toHaveCSS('border-radius', '0px');
  await expect(pay).toHaveCSS('font-family', CONSOLE_FONT);
  if (isMobile) {
    await expect
      .poll(() => pay.evaluate((element) => element.getBoundingClientRect().height), '主按钮触控高度')
      .toBeGreaterThanOrEqual(44);
  } else {
    await expect(pay).toHaveCSS('font-size', '12px');
    await expect(pay).toHaveCSS('height', '32px');
  }
  await pay.click();
  await expect(page).toHaveURL(new RegExp(`/client/invoices/${UNPAID.id}/pay$`));
  await expect(page.getByRole('button', { name: '支付宝', exact: true })).toBeEnabled();
  expect(invoiceWrites).toEqual([]);
  expect(errors).toEqual([]);
});

test('订单筛选组合日期、状态和类型，重置回首页，旧请求不会覆盖刷新结果', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  const order = {
    ...ORDER,
    amount: '120.50',
    type_label: '新购',
    product_full_path: '计算 / 云服务器 / 标准型',
    service_name: '示例实例',
    created_at: '2026-12-05 10:20:30',
    invoice: UNPAID,
  };
  const writes: string[] = [];
  const queries: URLSearchParams[] = [];
  let retry = false;
  let releaseOld: () => void;
  const oldResponse = new Promise<void>((resolve) => {
    releaseOld = resolve;
  });
  await page.route('**/api/v2/client/orders**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    if (request.method() !== 'GET' || !url.pathname.endsWith('/orders')) {
      writes.push(url.pathname);
      return route.abort();
    }
    const query = url.searchParams;
    queries.push(query);
    if (retry) {
      retry = false;
      return route.fulfill({ json: { code: 400, message: '订单读取失败' } });
    }
    const keyword = query.get('keyword');
    if (keyword === 'slow') await oldResponse;
    const list =
      keyword === 'slow'
        ? []
        : [
            order,
            {
              ...order,
              id: 20,
              order_no: 'ORDER-PAID',
              status: 1,
              invoice: PAID,
            },
            { ...order, id: 21, order_no: 'ORDER-NO-INVOICE', invoice: null },
          ];
    return route.fulfill({ json: { code: 0, data: { list, total: list.length ? 31 : 0 } } });
  });

  await page.goto('/client/orders', { waitUntil: 'domcontentloaded' });
  const orders = page.locator('.client-orders');
  const card = orders.locator('.record-card');
  const original = card.getByRole('link', { name: ORDER.order_no, exact: true });
  const button = (name: string) => orders.getByRole('button', { name, exact: true });
  const search = orders.getByRole('textbox', { name: '搜索订单号' });
  const latest = () => Object.fromEntries(queries[queries.length - 1]);
  await expect(original).toHaveAttribute('href', '/client/orders/19');
  await expect(card.getByRole('link', { name: UNPAID.invoice_no })).toHaveAttribute('href', '/client/invoices/41');
  await expect(button('去支付')).toHaveCount(1);
  await expect(button('取消')).toHaveCount(2);
  await expectNoHorizontalOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('订单记录.png'), fullPage: true });
  await button('取消').first().click();
  await expect(page.getByText('取消订单', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '再想想' }).click();

  await button('最近7天').click();
  await expect.poll(() => latest().start_date).toBeTruthy();
  expect(Date.parse(latest().end_date) - Date.parse(latest().start_date)).toBe(6 * 86400000);
  await button('本月').click();
  await expect.poll(() => latest().start_date).toMatch(/-01$/);
  await expect.poll(() => Number(latest().end_date.slice(-2))).toBeGreaterThanOrEqual(28);
  await button('待支付').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10', status: '0' });
  await card.locator('.arco-select-view').nth(1).click();
  await page.locator('.arco-select-option').getByText('新购', { exact: true }).click();
  await expect.poll(() => latest().type).toBe('new');
  await search.fill('  EXAMPLE  ');
  await button('查询').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10', status: '0', type: 'new', keyword: 'EXAMPLE' });
  await card.locator('.arco-select-view').first().click();
  await page.locator('.arco-select-option').getByText('已付款', { exact: true }).click();
  await expect(button('待支付')).toHaveAttribute('aria-pressed', 'false');
  await expect.poll(() => latest().status).toBe('1');

  if (isMobile) {
    await card.getByLabel('开始日期').fill('2026-12-02');
    await card.getByLabel('结束日期').fill('2026-12-05');
  } else {
    await card.getByPlaceholder('开始日期').click();
    const days = page.locator('.arco-picker-cell-in-view');
    await days.filter({ hasText: /^2$/ }).first().click();
    await days.filter({ hasText: /^5$/ }).first().click();
  }
  await expect.poll(latest).toMatchObject({
    start_date: expect.stringMatching(/-02$/),
    end_date: expect.stringMatching(/-05$/),
    status: '1',
    type: 'new',
  });
  await card.locator('.arco-pagination-item-next').click();
  await expect.poll(() => latest().page).toBe('2');
  const beforeRefresh = queries.length;
  await button('刷新').click();
  await expect.poll(() => queries.length).toBe(beforeRefresh + 1);
  await expect(original).toBeVisible();
  expect(latest().page).toBe('2');
  await button('重置').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10' });
  await expect(search).toHaveValue('');
  await expect(button('全部')).toHaveAttribute('aria-pressed', 'true');

  await search.fill('slow');
  await search.press('Enter');
  await expect.poll(() => latest().keyword).toBe('slow');
  await button('重置').click();
  await expect(original).toBeVisible();
  const oldFinished = page.waitForResponse((response) => response.url().includes('keyword=slow'));
  releaseOld!();
  await (await oldFinished).finished();
  await expect(original).toBeVisible();
  retry = true;
  await button('刷新').click();
  await expect(card.getByRole('alert')).toBeVisible();
  await button('重新加载').click();
  await expect(original).toBeVisible();
  await expectNoHorizontalOverflow(page);
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

test('账单记录保留充值单链接和部分付款入口，长单号可换行，详情参数进入对应账单', async ({ page, isMobile }) => {
  const errors = await preparePage(page);
  const number = `INV-${'20261212'.repeat(6)}`;
  const recharge = {
    ...UNPAID,
    invoice_no: number,
    type: 'recharge',
    type_label: '充值',
    status: 3,
    order: null as typeof ORDER | null,
    payment_summary: { id: 28, payment_no: 'PAY-EXAMPLE-28', status: 0 },
  };
  await page.route('**/api/v2/client/invoices**', (route) => {
    const listRequest = new URL(route.request().url()).pathname.endsWith('/invoices');
    const data = listRequest
      ? { list: [recharge], total: 1 }
      : {
          invoice: {
            id: 41,
            basic: { invoice_no: number, status: 3, type: 'recharge' },
            financial: { amount: '120.50' },
          },
        };
    return route.fulfill({ json: { code: 0, data } });
  });
  if (isMobile) await page.setViewportSize({ width: 320, height: 760 });
  await page.goto('/client/invoices', { waitUntil: 'domcontentloaded' });
  const card = page.locator('.client-invoices .record-card');
  const link = card.getByRole('link', { name: number });
  await expect(link).toHaveAttribute('href', '/client/invoices/41');
  await expect(card.getByRole('link', { name: 'PAY-EXAMPLE-28' })).toHaveAttribute('href', '/client/payments/28');
  await expect(card.getByRole('button', { name: '去支付' })).toBeVisible();
  await expectNoHorizontalOverflow(page);
  await page.goto('/client/invoices?detail=41', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/client\/invoices\/41$/);
  await expect(page.locator('.invoice-detail-page')).toContainText(number);
  expect(errors).toEqual([]);
});

test('充值记录支持组合筛选和关联跳转，充值详情可复制单号并在刷新失败后重试', async ({ page, isMobile }) => {
  const errors = await preparePage(page);
  await page.clock.install({ time: new Date(2026, 11, 12, 12) });
  await page.addInitScript(() => {
    let copied = '';
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        writeText: async (text: string) => {
          copied = text;
        },
        readText: async () => copied,
      },
    });
  });

  const invoiceNo = `INV-${'20261212'.repeat(7)}`;
  const payment = {
    id: 28,
    payment_no: `PAY-${'20261212'.repeat(7)}`,
    trade_no: `TRADE-${'12345678'.repeat(7)}`,
    gateway: 'alipay',
    gateway_key: 'alipay',
    gateway_label: '支付宝',
    status: 0,
    amount: '120.50',
    created_at: '2026-12-04 10:20:30',
  };
  const row = { ...payment, invoice_id: 41, invoice_no: invoiceNo, invoice_status: 0, invoice_type: 'recharge' };
  const other = {
    ...payment,
    id: 29,
    payment_no: 'PAY-OTHER',
    trade_no: '',
    gateway: 'wechat',
    gateway_key: 'wechat',
    gateway_label: '微信支付',
    status: 1,
    created_at: '2026-12-08 10:00:00',
    invoice_no: '',
  };
  const queries: URLSearchParams[] = [];
  const writes: string[] = [];
  let failList = false;
  let failDetail = false;
  await page.route(/\/api\/v2\/client\/(?:payments|invoices|recharge)(?:[/?]|$)/, (route) => {
    const request = route.request();
    const { pathname, searchParams } = new URL(request.url());
    if (request.method() !== 'GET') {
      writes.push(`${request.method()} ${pathname}`);
      return route.abort();
    }
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (pathname.endsWith('/payments')) {
      queries.push(searchParams);
      if (failList) return route.fulfill({ json: { code: 400, message: '充值记录读取失败' } });
      const keyword = searchParams.get('keyword') ?? '';
      const status = searchParams.get('status');
      const channel = searchParams.get('type');
      const start = searchParams.get('start_date');
      const end = searchParams.get('end_date');
      const list = [row, other].filter((item) => {
        const date = item.created_at.slice(0, 10);
        return (
          (!start || date >= start) &&
          (!end || date <= end) &&
          (status === null || String(item.status) === status) &&
          (!channel || item.gateway_key === channel) &&
          [item.payment_no, item.trade_no, item.invoice_no].some((value) => value.includes(keyword))
        );
      });
      return respond({ list, total: list.length });
    }
    if (pathname.endsWith('/payments/28')) {
      if (failDetail) return route.fulfill({ json: { code: 400, message: '充值详情读取失败' } });
      return respond({
        ...payment,
        invoice: { id: 41, invoice_no: invoiceNo, status: 0, amount: '120.50', paid_amount: 0 },
      });
    }
    if (pathname.endsWith('/invoices/41')) {
      const basic = { invoice_no: invoiceNo, status: 0, type: 'recharge' };
      return respond({ invoice: { id: 41, basic, financial: { amount: '120.50', paid_amount: '0.00' } } });
    }
    return route.abort();
  });

  if (isMobile) await page.setViewportSize({ width: 320, height: 760 });
  await page.goto('/client/payments', { waitUntil: 'domcontentloaded' });
  await expect(page.getByRole('heading', { name: '充值记录', exact: true })).toBeVisible();
  const list = page.locator('.record-card');
  const button = (name: string) => page.getByRole('button', { name, exact: true });
  const paymentLink = list.getByRole('link', { name: payment.payment_no, exact: true });
  const listInvoice = list.getByRole('link', { name: invoiceNo, exact: true });
  const latest = () => Object.fromEntries(queries.at(-1) ?? []);
  await expect(paymentLink).toHaveAttribute('href', '/client/payments/28');
  await expect(listInvoice).toHaveAttribute('href', '/client/invoices/41');
  await expect(list).toContainText(payment.trade_no);
  await expectNoHorizontalOverflow(page);
  await listInvoice.click();
  await expect(page).toHaveURL(/\/client\/invoices\/41$/);
  await expect(page.getByRole('heading', { name: '账单详情', exact: true })).toBeVisible();
  await page.goBack();
  await expect(paymentLink).toBeVisible();

  await button('最近7天').click();
  await expect.poll(latest).toMatchObject({ start_date: '2026-12-06', end_date: '2026-12-12' });
  await expect(list.getByText(other.payment_no, { exact: true })).toBeVisible();
  await expect(paymentLink).toHaveCount(0);
  await button('本月').click();
  await expect.poll(latest).toMatchObject({ start_date: '2026-12-01', end_date: '2026-12-31' });
  await expect(paymentLink).toBeVisible();
  await button('全部').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10' });
  await list.getByRole('combobox', { name: '全部状态', exact: true }).click();
  await page.locator('.arco-select-option').getByText('成功', { exact: true }).click();
  await expect.poll(latest).toMatchObject({ status: '1' });
  await expect(paymentLink).toHaveCount(0);
  await button('待支付').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10', status: '0' });
  await expect(list.getByRole(isMobile ? 'article' : 'table').getByText('待支付', { exact: true })).toBeVisible();
  await expect(list.getByText(other.payment_no, { exact: true })).toHaveCount(0);

  await list.getByRole('combobox', { name: '全部渠道', exact: true }).click();
  await page.locator('.arco-select-option').getByText('支付宝', { exact: true }).click();
  await expect.poll(latest).toMatchObject({ type: 'alipay', status: '0' });
  await expect(paymentLink).toBeVisible();
  if (isMobile) {
    await list.getByLabel('开始日期').fill('2026-12-02');
    await list.getByLabel('结束日期').fill('2026-12-05');
  } else {
    await list.getByPlaceholder('开始日期').click();
    const days = page.locator('.arco-picker-cell-in-view:visible');
    await days.filter({ hasText: /^2$/ }).first().click();
    await days.filter({ hasText: /^5$/ }).first().click();
  }
  const search = list.getByRole('textbox', { name: /搜索商家订单号/ });
  await search.fill(`  ${payment.trade_no}  `);
  await search.press('Enter');
  await expect.poll(latest).toEqual({
    page: '1',
    page_size: '10',
    status: '0',
    type: 'alipay',
    start_date: '2026-12-02',
    end_date: '2026-12-05',
    keyword: payment.trade_no,
  });
  await expect(paymentLink).toBeVisible();
  failList = true;
  await button('刷新').click();
  await expect(list.getByRole('alert')).toContainText('充值记录读取失败');
  failList = false;
  await button('重新加载').click();
  await expect(paymentLink).toBeVisible();
  await button('重置').click();
  await expect.poll(latest).toEqual({ page: '1', page_size: '10' });
  await expect(search).toHaveValue('');

  await paymentLink.click();
  await expect(page).toHaveURL(/\/client\/payments\/28$/);
  const detail = page.locator('.payment-detail-page');
  const header = detail.locator('.client-page-heading');
  await expect(header.getByRole('heading', { name: '充值详情', exact: true })).toBeVisible();
  await expect(header.getByRole('link', { name: '返回充值记录' })).toHaveAttribute('href', '/client/payments');
  await expect(header.getByText('待支付', { exact: true })).toBeVisible();
  await header.getByRole('button', { name: '复制商家订单号' }).click();
  await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(payment.payment_no);
  const info = detail.getByRole('region', { name: '支付信息' });
  const related = detail.getByRole('region', { name: '关联账单' });
  await expect(info).toContainText(payment.trade_no);
  await expect(info).toContainText('¥120.50');
  await expect(related.locator('.detail-kv-item').filter({ hasText: '已付金额' })).toContainText('¥0.00');
  await expect(detail.getByRole('tab')).toHaveCount(0);
  await expectNoHorizontalOverflow(page);

  failDetail = true;
  await header.getByRole('button', { name: '刷新', exact: true }).click();
  await expect(detail.getByRole('alert')).toContainText('详情加载失败');
  await expect(related).toHaveCount(0);
  failDetail = false;
  await detail.getByRole('button', { name: '重新加载' }).click();
  await expect(info).toBeVisible();
  const detailInvoice = related.getByRole('link', { name: invoiceNo, exact: true });
  await expect(detailInvoice).toHaveAttribute('href', '/client/invoices/41');
  await detailInvoice.click();
  await expect(page).toHaveURL(/\/client\/invoices\/41$/);
  await expect(page.locator('.invoice-detail-page')).toContainText(invoiceNo);
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

function invoiceDetails() {
  return {
    id: UNPAID.id,
    basic: {
      invoice_no: UNPAID.invoice_no,
      type: 'new',
      type_label: '新购',
      status: 0,
      billing_cycle: 'monthly',
      due_date: '2026-12-15 16:00:00',
    },
    financial: { amount: '120.50', discount: '8.50', paid_amount: '20.00', payable_amount: '100.50' },
    timestamps: { created_at: '2026-12-12 09:00:00' },
    display: { product_display_name: '轻量云服务器 / 标准型' },
    order: { ...ORDER, type_label: '新购' },
    configuration: { config_snapshot: { cpu: 4, memory: 4096 }, coupon_code: 'EXAMPLE' },
    items: [
      {
        id: 101,
        description: '轻量云服务器',
        quantity: 2,
        unit_price: '64.50',
        discount_amount: '8.50',
        amount: '120.50',
      },
    ],
    payment_chain: {
      payments: [
        {
          id: 23,
          payment_no: 'PAY-EXAMPLE-23',
          trade_no: `TRANSFER-${'1234'.repeat(8)}`,
          amount: '20.00',
          gateway_label: '余额',
          status: 1,
        },
      ],
    },
    payment_options: {
      can_cancel: true,
      payment_security: {
        can_pay: true,
        session_token: crypto.randomUUID(),
        expires_at: new Date(Date.now() + 600_000).toISOString(),
      },
      pay_methods: [
        { key: 'alipay', name: '支付宝', payment_type: 'alipay' },
        { key: 'balance', name: '余额支付', payment_type: 'balance' },
      ],
    },
  };
}

test('订单详情显示配置与关联账单，失败可重试，账单明细及关联支付可逐项核对', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  const writes: string[] = [];
  const invoice = invoiceDetails();
  let fail = false;
  await page.route(/\/api\/v2\/client\/(orders|invoices)\//, (route) => {
    const request = route.request();
    if (request.method() !== 'GET') {
      writes.push(request.method());
      return route.abort();
    }
    if (fail) return route.fulfill({ json: { code: 400, message: '读取失败' } });
    const data = request.url().includes('/orders/')
      ? {
          ...ORDER,
          type_label: '新购',
          amount: '120.50',
          discount: '8.50',
          paid_amount: '20.00',
          billing_cycle: 'monthly',
          created_at: '2026-12-12 09:00:00',
          product_full_path: '轻量云服务器 / 标准型',
          invoice: UNPAID,
          config_snapshot: { remark: '示例配置' },
          service: { instance_id: 17, hostname: 'example.test' },
        }
      : { invoice };
    return route.fulfill({ json: { code: 0, data } });
  });
  await page.goto('/client/orders/19', { waitUntil: 'domcontentloaded' });
  const heading = page.locator('.finance-detail .client-page-heading');
  const tab = (name: string) => page.locator('.detail-tabs .arco-tabs-tab').filter({ hasText: name });
  await expect(heading.getByRole('heading', { name: '订单详情' })).toBeVisible();
  await expect(heading.getByRole('link', { name: '返回订单列表' })).toHaveAttribute('href', '/client/orders');
  await expect(heading.getByRole('button', { name: '复制订单号' })).toBeVisible();
  await expect(tab('基础信息')).toHaveCSS('font-size', '14px');
  await expect(tab('基础信息')).toHaveCSS('height', isMobile ? '44px' : '40px');
  if (!isMobile) await expect(heading).toHaveCSS('height', '51px');
  await expect(page.locator('.detail-kv-grid').first()).toContainText('¥120.50');
  await expectNoHorizontalOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('订单详情.png'), fullPage: true });
  await heading.getByRole('button', { name: '取消订单' }).click();
  await page.getByRole('button', { name: '再想想' }).click();
  await tab('商品配置').click();
  await expect(page.getByText('示例配置', { exact: true })).toBeVisible();
  await tab('关联信息').click();
  await expect(page.getByText('example.test')).toBeVisible();
  fail = true;
  await heading.getByRole('button', { name: '刷新' }).click();
  await expect(page.getByRole('alert').filter({ hasText: '订单详情加载失败' })).toBeVisible();
  await expect(page.locator('.arco-message-error').filter({ hasText: '读取失败' })).toHaveCount(1);
  await expect(heading.getByRole('button', { name: '去支付' })).toHaveCount(0);
  fail = false;
  await page.getByRole('button', { name: '重新加载' }).click();
  await tab('关联信息').click();
  await page.getByRole('link', { name: UNPAID.invoice_no, exact: true }).click();
  await expect(page).toHaveURL(/\/client\/invoices\/41$/);
  await expect(heading.getByRole('heading', { name: '账单详情' })).toBeVisible();
  await expect(page.locator('.detail-kv-grid').first()).toContainText('¥100.50');
  await tab('账单明细').click();
  const active = page.locator('.arco-tabs-content-item-active');
  await expect(active).toContainText('-¥8.50');
  await expect(active).toContainText('¥120.50');
  if (!isMobile) await expect(active.locator('tbody td:last-child .arco-table-cell')).toHaveCSS('text-align', 'right');
  await expectNoHorizontalOverflow(page);
  await expect(page.locator('.arco-message-error')).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath('账单明细.png'), fullPage: true });
  await tab('关联支付').click();
  await expect(active).toContainText('PAY-EXAMPLE-23');
  await expect(active).toContainText('¥20.00');
  await expectNoHorizontalOverflow(page);
  await tab('关联订单').click();
  await expect(active.getByRole('link', { name: ORDER.order_no })).toHaveAttribute('href', '/client/orders/19');
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

test('账单支付按会话及渠道控制操作，确认框可退出，扫码弹窗可手动核实支付结果', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  const invoice = invoiceDetails();
  const { payment_options: options } = invoice;
  const methods = options.pay_methods;
  const writes: string[] = [];
  let paid = false;
  await page.route('**/api/v2/client/invoices**', (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (request.method() !== 'GET') {
      writes.push(path);
      if (path.endsWith('/pay/alipay')) {
        return respond({
          qr_code: 'example-payment',
          amount: '100.50',
          payment_no: 'PAY-TEST-41',
          poll_token: crypto.randomUUID(),
        });
      }
      return route.abort();
    }
    if (path.endsWith('/pay/alipay/status')) {
      // 新购账单扫码支付成功后带出刚开通的实例，前端据此自动进入实例控制台。
      return respond({
        paid,
        ...(paid ? { invoice: { id: UNPAID.id, type: 'new', status: 1, service_id: 17 } } : {}),
      });
    }
    if (paid) invoice.basic.status = 1;
    return respond({ invoice });
  });
  if (isMobile) await page.setViewportSize({ width: 320, height: 780 });
  await page.goto('/client/invoices/41/pay', { waitUntil: 'domcontentloaded' });
  const pay = page.locator('.invoice-pay-page');
  const button = (name: string) => pay.getByRole('button', { name, exact: true });
  await expect(pay.getByRole('heading', { name: '账单支付' })).toBeVisible();
  await expect(pay.getByRole('link', { name: '返回账单' })).toHaveAttribute('href', '/client/invoices/41');
  await expect(pay.locator('.summary-total')).toContainText('¥100.50');
  await expect(button('支付宝')).toHaveAttribute('aria-pressed', 'true');
  await expectNoHorizontalOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('账单支付.png'), fullPage: true });
  await pay.getByText('商品配置', { exact: true }).click();
  await expect(pay.getByText('机器基础信息')).toBeVisible();
  await button('取消账单').click();
  await page.getByRole('button', { name: '再想想' }).click();
  await button('余额支付').click();
  await button('确认余额支付').click();
  const confirm = page.locator('.arco-modal').filter({ hasText: '确认使用账户余额支付' });
  await expect(confirm).toContainText('100.50');
  await confirm.getByRole('button', { name: '取消', exact: true }).click();
  expect(writes).toEqual([]);

  options.pay_methods = [];
  options.can_cancel = false;
  await button('刷新状态').click();
  await expect(pay.getByText('暂无可用支付方式')).toBeVisible();
  await expect(button('取消账单')).toHaveCount(0);
  options.pay_methods = methods;
  options.payment_security.expires_at = new Date(Date.now() - 60000).toISOString();
  await button('刷新状态').click();
  await expect(pay.getByText('已过期', { exact: true })).toBeVisible();
  await expect(button('生成支付宝二维码')).toBeDisabled();
  options.payment_security.expires_at = new Date(Date.now() + 600000).toISOString();
  await button('刷新状态').click();
  await button('生成支付宝二维码').click();
  await expect(page.locator('.dialog-qrcode svg')).toBeVisible();
  await expect(page.locator('.dialog-meta')).toContainText('PAY-TEST-41');
  await expectNoHorizontalOverflow(page);
  paid = true;
  await page.getByRole('button', { name: '我已完成支付，刷新状态' }).click();
  await expect(page).toHaveURL(/\/client\/services\/17$/);
  // 支付成功后不再停留在订单/账单页；已支付状态仍可在账单详情核对。
  await page.goto('/client/invoices/41', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.invoice-detail-page .detail-title')).toContainText('已支付');
  await expect(page.getByRole('button', { name: '去支付', exact: true })).toHaveCount(0);
  expect(writes).toEqual(['/api/v2/client/invoices/41/pay/alipay']);
  expect(errors).toEqual([]);
});

test('续费账单展示实例和到期信息，余额抵扣仅在支持的支付渠道可选', async ({ page, isMobile }) => {
  const errors = await preparePage(page);
  const invoice = invoiceDetails();
  invoice.basic.type = 'renew';
  invoice.basic.type_label = '续费';
  const writes: string[] = [];
  await page.route('**/api/v2/client/auth/info**', (route) =>
    route.fulfill({
      json: { code: 0, data: { ...USER_INFO, cash_balance: '30.00' } },
    }),
  );
  await page.route('**/api/v2/client/invoices**', (route) => {
    if (route.request().method() !== 'GET') {
      writes.push(route.request().method());
      return route.abort();
    }
    return route.fulfill({
      json: {
        code: 0,
        data: {
          invoice: {
            ...invoice,
            service: { id: 111, name: `续费实例-${'example'.repeat(10)}`, expires_at: '2036-01-10 10:00:00' },
          },
        },
      },
    });
  });
  if (isMobile) await page.setViewportSize({ width: 320, height: 780 });
  await page.goto('/client/invoices/41/pay', { waitUntil: 'domcontentloaded' });
  const pay = page.locator('.invoice-pay-page');
  await expect(pay.getByRole('link', { name: '查看实例' })).toHaveAttribute('href', '/client/services/111');
  await expect(pay.getByText('续费后到期')).toBeVisible();
  await expect(pay.getByText('2036-02-10 10:00:00')).toBeVisible();
  await pay.getByText('支付宝支付时使用余额抵扣').click();
  await expect(pay.locator('.deduction-summary')).toContainText('¥70.50');
  await expectNoHorizontalOverflow(page);
  await pay.getByRole('button', { name: '余额支付', exact: true }).click();
  await expect(pay.locator('.deduction-panel')).toHaveCount(0);
  await expect(pay.locator('.summary-total')).toContainText('¥100.50');
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

test('工单列表、输入焦点和弹层使用同一主题，换肤后禁用态仍可辨认', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({
      json: { code: 0, data: { brand_primary_color: '#6f3cc3' } },
    }),
  );
  const writes: string[] = [];
  await page.route('**/api/v2/client/tickets**', (route) => {
    if (route.request().method() !== 'GET') writes.push(route.request().method());
    return route.fulfill({ json: { code: 0, data: { list: [], total: 0 } } });
  });
  await page.goto('/client/tickets');
  const accent = 'rgb(111, 60, 195)';
  const title = page.getByRole('heading', { level: 1, name: '工单支持', exact: true });
  const create = page.locator('.ticket-filter-actions').getByRole('button', { name: '提交工单' });
  await expect(title).toHaveCSS('font-size', '16px');
  await expect(create).toHaveCSS('background-color', accent);
  await expect(create).toHaveCSS('height', isMobile ? '44px' : '32px');
  await expectNoHorizontalOverflow(page);
  await create.click();
  const dialog = page.getByRole('dialog', { name: '提交工单' });
  const input = page.getByRole('textbox', { name: '工单标题', exact: true });
  const field = dialog.locator('.arco-input-wrapper').filter({ has: input });
  const submit = dialog.getByRole('button', { name: '提交工单' });
  await expect(submit).toBeDisabled();
  await expect(submit).not.toHaveCSS('background-color', accent);
  await input.focus();
  await expect(field).toHaveCSS('border-top-color', accent);
  await input.fill('测试主题');
  await expect(submit).toBeEnabled();
  await expect(submit).toHaveCSS('background-color', accent);
  await expect(input).toHaveCSS('font-size', isMobile ? '16px' : '12px');
  await page.screenshot({ path: testInfo.outputPath('工单表单.png') });
  await page.keyboard.press('Escape');
  await expect(dialog).toBeHidden();
  await page.getByRole('button', { name: '系统设置', exact: true }).click();
  const drawer = page.locator('.setting-drawer-container');
  await drawer
    .locator('.setting-mode-option')
    .filter({ hasText: /^深色$/ })
    .click();
  await drawer.locator('.arco-drawer-close-btn').click();
  await expect(drawer).toBeHidden();
  await expect(title).toHaveCSS('color', 'rgb(231, 237, 247)');
  await expect(page.locator('.client-page-heading')).toHaveCSS('background-color', 'rgb(28, 36, 50)');
  await create.click();
  await expect(submit).toBeDisabled();
  await expect(field).toHaveCSS('background-color', 'rgb(28, 36, 50)');
  await expect(dialog).not.toHaveCSS('background-color', WHITE);
  await expectNoHorizontalOverflow(page);
  expect(writes).toEqual([]);
  expect(errors).toEqual([]);
});

test('工单可上传与预览附件，回车回复失败保留草稿，确认关闭后停止回复', async ({ page, isMobile }, testInfo) => {
  const errors = await preparePage(page);
  const ticketId = 27;
  const draftText = '附图中的问题仍然存在';
  const failureMessage = '示例回复没有保存';
  const ticket = {
    id: ticketId,
    user_id: 1,
    subject: '回归用示例工单',
    content: '这是工单的原始问题。',
    department: 'support',
    priority: 2,
    status: 2,
    close_reason_label: '',
  };
  const replies = [
    {
      id: 1,
      user_id: 2,
      sender_name: '技术支持',
      is_staff: true,
      content: '请补充问题截图。',
      attachments: [] as string[],
    },
  ];
  const writes: unknown[] = [];
  let closures = 0;
  let releaseReply!: () => void;
  const replyGate = new Promise<void>((resolve) => {
    releaseReply = resolve;
  });
  let releaseUpload!: () => void;
  const uploadGate = new Promise<void>((resolve) => {
    releaseUpload = resolve;
  });

  await page.route('**/__e2e__/ticket.png', (route) => route.fulfill({ contentType: 'image/png', body: IMAGE }));
  await page.route('**/api/v2/client/tickets/**', async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (path.endsWith('/upload-images')) {
      await uploadGate;
      return respond(ATTACHMENT);
    }
    if (path.endsWith(`/${ticketId}/replies`)) {
      if (request.method() === 'GET') return respond({ list: replies, total: replies.length });
      const payload = request.postDataJSON();
      writes.push(payload);
      if (writes.length === 1) {
        await replyGate;
        return route.fulfill({ json: { code: 40900, message: failureMessage } });
      }
      replies.push({
        id: 2,
        user_id: 1,
        sender_name: '示例用户',
        is_staff: false,
        content: payload.content,
        attachments: [ATTACHMENT.url],
      });
      ticket.status = 1;
      return respond({});
    }
    if (path.endsWith(`/${ticketId}/closures`)) {
      expect(request.method()).toBe('POST');
      closures += 1;
      ticket.status = 3;
      ticket.close_reason_label = '用户关闭';
      return respond({});
    }
    if (path.endsWith(`/${ticketId}`)) return respond({ ticket });
    return route.fallback();
  });

  await page.goto(`/client/tickets/${ticketId}`, { waitUntil: 'domcontentloaded' });
  const originalMessage = page.getByText(ticket.content, { exact: true });
  await expect(originalMessage).toBeVisible();
  await expect(originalMessage).toHaveCSS('font-family', CONSOLE_FONT);
  if (!isMobile) await expect(originalMessage).toHaveCSS('font-size', '12px');
  await expect(page.getByText('请补充问题截图。', { exact: true })).toBeVisible();
  const draft = page.getByRole('textbox', { name: '输入回复内容...' });
  const send = page.getByRole('button', { name: '发送', exact: true });
  const upload = page.getByLabel('上传图片', { exact: true });
  if (isMobile) {
    const tabs = page.locator('.mobile-ticket-tabs .arco-tabs-tab');
    await tabs.filter({ hasText: /^详情$/ }).click();
    await expect(page.locator('.mobile-detail-card').getByText('技术支持', { exact: true })).toBeVisible();
    await expect(draft).toBeHidden();
    await tabs.filter({ hasText: /^交流$/ }).click();
    for (const label of ['返回工单列表', '关闭工单']) {
      const button = page.getByRole('button', { name: label, exact: true });
      expect(
        await button.evaluate((element) => {
          const bounds = element.getBoundingClientRect();
          const text = document.createRange();
          text.selectNodeContents(element);
          const content = text.getBoundingClientRect();
          return (
            bounds.height >= 44 &&
            bounds.left >= 0 &&
            bounds.right <= document.documentElement.clientWidth &&
            content.left >= bounds.left &&
            content.right <= bounds.right
          );
        }),
        `${label}的文字与触屏点击区应完整显示`,
      ).toBe(true);
    }
  }
  await expect(send).toBeDisabled();
  await draft.focus();
  await draft.press('Shift+Tab');
  await expect(upload).toBeFocused();
  await draft.fill(draftText);
  try {
    const [uploadRequest] = await Promise.all([
      page.waitForRequest((request) => request.url().endsWith('/tickets/upload-images')),
      upload.setInputFiles({ name: 'example.png', mimeType: 'image/png', buffer: IMAGE }),
    ]);
    expect(uploadRequest.method()).toBe('POST');
    expect(uploadRequest.headers()['content-type']).toContain('multipart/form-data');
    await expect(send).toBeDisabled();
  } finally {
    releaseUpload();
  }
  await expect(send).toBeEnabled();
  const replyAttachments = page.locator('.reply-attachments');
  await replyAttachments.getByRole('button', { name: /附件/ }).click();
  const preview = page.getByRole('dialog', { name: '附件预览' });
  const image = preview.getByRole('img', { name: '附件预览' });
  await expect(image).toBeVisible();
  await expect(preview).toHaveCSS('border-radius', '0px');
  await expect(preview).toHaveCSS('font-family', CONSOLE_FONT);
  await expectNoHorizontalOverflow(page);
  await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.naturalWidth)).toBe(1);
  await page.keyboard.press('Escape');
  await expect(preview).toBeHidden();

  const draftWidth = (await draft.boundingBox())!.width;
  try {
    await draft.press('Enter');
    await expect(send).toHaveClass(/(?:^|\s)arco-btn-loading(?:\s|$)/);
    expect((await draft.boundingBox())!.width, '发送时输入框宽度保持不变').toBe(draftWidth);
  } finally {
    releaseReply();
  }
  await expect(page.getByText(failureMessage, { exact: true })).toBeVisible();
  await expect(draft).toHaveValue(draftText);
  await expect(replyAttachments.getByRole('img', { name: '附件' })).toBeVisible();
  await send.click();
  await expect(page.getByText(draftText, { exact: true })).toBeVisible();
  await expect(draft).toHaveValue('');
  expect(writes).toEqual([
    { content: draftText, attachments: [ATTACHMENT.path] },
    { content: draftText, attachments: [ATTACHMENT.path] },
  ]);

  await expectNoHorizontalOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('Arco工单交流.png'), fullPage: true });
  const close = page.getByRole('button', { name: '关闭工单', exact: true });
  const confirmation = page.getByRole('dialog', { name: '确认关闭工单' });
  await close.click();
  await confirmation.getByRole('button', { name: '取消', exact: true }).click();
  await expect(confirmation).toBeHidden();
  expect(closures).toBe(0);
  await close.click();
  await confirmation.getByRole('button', { name: '确认关闭', exact: true }).click();
  await expect(page.getByText('此工单已关闭', { exact: true })).toBeVisible();
  await expect(draft).toBeHidden();
  expect(closures).toBe(1);
  expect(errors).toEqual([]);
});
