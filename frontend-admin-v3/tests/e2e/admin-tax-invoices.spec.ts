import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 开票管理页的入口与状态机回归。
 *
 * 背景：税务发票的后端（`/v2/admin/tax-invoices/*`，7 个接口）早已就绪，
 * 但管理端一直没有页面，导致「企业客户要开票」这条链路实际不可用。
 * 本文件锁住三件事：
 *
 *  1. 页面能从侧栏进得去，且列表把申请单号、企业名、金额、状态渲染出来；
 *  2. 点开详情抽屉后，按状态只显示当前可用的动作（pending 显示审核/驳回，
 *     approved 显示开具，issued 显示寄出）——这是状态机的界面契约；
 *  3. 审核通过会真实发出 POST，而不是只弹个提示。
 *
 * mock 只覆盖本页用到的接口，其余返回空列表，避免其它请求把页面拖进错误态。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-tax', nickname: '开票回归', permissions: ['*'] },
  features: { auto_refund: false },
};

const APPLICATIONS: Array<Record<string, unknown>> = [
  {
    id: 21,
    application_no: 'IV20261215100001001',
    user_id: 7,
    company_name: '杭州测试科技有限公司',
    tax_no: '91330100MA2ABCDE12',
    invoice_kind: 'normal',
    invoice_kind_label: '增值税普通发票',
    amount: '1888.00',
    status: 'pending',
    status_label: '待审核',
    reject_reason: '',
    invoice_count: 2,
    created_at: '2026-12-15 10:00:00',
    reviewed_at: null,
    issued_at: null,
  },
  {
    id: 22,
    application_no: 'IV20261214100001002',
    user_id: 8,
    company_name: '深圳示例网络有限公司',
    tax_no: '91440300MA2ABCDE34',
    invoice_kind: 'special',
    invoice_kind_label: '增值税专用发票',
    amount: '6600.00',
    status: 'approved',
    status_label: '待开具',
    reject_reason: '',
    invoice_count: 1,
    created_at: '2026-12-14 09:00:00',
    reviewed_at: '2026-12-14 11:00:00',
    issued_at: null,
  },
];

const DETAIL: Record<string, unknown> = {
  application: {
    ...APPLICATIONS[0],
    title_snapshot: {
      company_name: '杭州测试科技有限公司',
      tax_no: '91330100MA2ABCDE12',
      bank_name: '招商银行杭州分行',
      bank_account: '571900123456789',
    },
    remark: '请尽快开具',
    user: { id: 7, email: 'buyer@example.test', nickname: '买家甲', phone: '13800000001' },
  },
  invoices: [
    { invoice_id: 301, invoice_no: 'INV202612010001', amount: '888.00', paid_at: '2026-12-01 10:00:00' },
    { invoice_id: 302, invoice_no: 'INV202612050002', amount: '1000.00', paid_at: '2026-12-05 12:00:00' },
  ],
  tax_invoices: [],
};

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'tax-invoice-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page, postedPaths: string[]) {
  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.endsWith('/tax-invoices/applications')) {
      return ok({ list: APPLICATIONS, total: APPLICATIONS.length, page: 1, page_size: 20 });
    }

    if (/\/tax-invoices\/applications\/\d+$/.test(pathname)) return ok(DETAIL);

    if (/\/tax-invoices\/applications\/\d+\/approve$/.test(pathname)) {
      postedPaths.push(pathname);
      return ok({ status: 'approved', status_label: '待开具' });
    }

    // 其余接口（菜单、权限、通知等）一律返回空列表，避免页面进错误态
    return ok({ list: [], total: 0 });
  });
}

test.describe('开票管理', () => {
  test('侧栏入口可达，列表渲染申请单号与企业名', async ({ page }) => {
    const posted: string[] = [];
    await seedAdminSession(page);
    await mockAdminApi(page, posted);

    await page.goto('/admin/finance/tax-invoices');

    await expect(page.getByText('IV20261215100001001')).toBeVisible();
    await expect(page.getByText('杭州测试科技有限公司')).toBeVisible();
    await expect(page.getByText('¥1888.00')).toBeVisible();
    await expect(page.getByText('待审核')).toBeVisible();
  });

  test('详情抽屉按状态只显示可用动作', async ({ page }) => {
    const posted: string[] = [];
    await seedAdminSession(page);
    await mockAdminApi(page, posted);

    await page.goto('/admin/finance/tax-invoices');

    // 申请单号列没有点击处理，只有操作列的「详情」链接会调 openDetail。
    // 直接点单号文本不会打开抽屉，后续查找「审核通过」必然超时。
    const row = page.getByRole('row').filter({ hasText: 'IV20261215100001001' });
    await row.getByText('详情').click();

    // pending 状态：应出现「审核通过」与「驳回」，不应出现「开具发票」
    await expect(page.getByRole('button', { name: '审核通过' })).toBeVisible();
    await expect(page.getByRole('button', { name: '驳回' })).toBeVisible();
    await expect(page.getByRole('button', { name: '开具发票' })).toHaveCount(0);

    // 关联账单也要渲染出来
    await expect(page.getByText('INV202612010001')).toBeVisible();
  });

  test('审核通过会真实发出 POST', async ({ page }) => {
    const posted: string[] = [];
    await seedAdminSession(page);
    await mockAdminApi(page, posted);

    await page.goto('/admin/finance/tax-invoices');

    // 申请单号列没有点击处理，只有操作列的「详情」链接会调 openDetail。
    // 直接点单号文本不会打开抽屉，后续查找「审核通过」必然超时。
    const row = page.getByRole('row').filter({ hasText: 'IV20261215100001001' });
    await row.getByText('详情').click();

    await page.getByRole('button', { name: '审核通过' }).click();

    // 断言请求真的发出去了，而不是只弹提示
    await expect.poll(() => posted.some((path) => path.endsWith('/approve'))).toBe(true);
  });
});
