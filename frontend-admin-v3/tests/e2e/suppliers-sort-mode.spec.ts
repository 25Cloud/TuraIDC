import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

// 上游商品：数组序＝ID 升序（101 起），但上游排序字段把两个分组与组内顺序整体倒过来，
// 于是「按上游排序」与「按 ID」在分组序和组内序上都不同，可以用来看清左栏到底按哪套键排。
// 分组序 10（云服务器，ID 较大）在前、20（虚拟主机）在后，组内 order 1 又在 order 2 之前。
const REMOTE_PRODUCTS = [
  {
    id: 101,
    name: '虚拟主机基础版',
    is_connected: false,
    remote_group_path: ['虚拟主机'],
    upstream_group_sort: 20,
    sort_order: 2,
  },
  {
    id: 102,
    name: '虚拟主机专业版',
    is_connected: false,
    remote_group_path: ['虚拟主机'],
    upstream_group_sort: 20,
    sort_order: 1,
  },
  {
    id: 201,
    name: '香港轻量',
    is_connected: false,
    remote_group_path: ['云服务器'],
    upstream_group_sort: 10,
    sort_order: 2,
  },
  {
    id: 202,
    name: '香港标准',
    is_connected: false,
    remote_group_path: ['云服务器'],
    upstream_group_sort: 10,
    sort_order: 1,
  },
];

// 非魔方上游：目录里没有任何排序字段，此时「魔方排序」是假开关，应禁用
const REMOTE_PRODUCTS_WITHOUT_SORT = REMOTE_PRODUCTS.map((item) => ({
  id: item.id,
  name: item.name,
  is_connected: item.is_connected,
  remote_group_path: item.remote_group_path,
}));

const LOCAL_GROUPS = [
  {
    id: 56,
    name: '云服务器',
    parent_id: 0,
    level: 1,
    product_type: 'cloud_server',
    first_product_group_id: 56,
    first_product_group_code: 'cloud',
    status: 1,
    children: [
      {
        id: 57,
        name: '轻量应用',
        parent_id: 56,
        level: 2,
        product_type: 'cloud_server',
        first_product_group_id: 56,
        first_product_group_code: 'cloud',
        second_product_group_id: 57,
        effective_product_group_id: 57,
        effective_product_group_level: 2,
        status: 1,
        children: [] as unknown[],
      },
    ],
  },
];

const SUPPLIERS = [
  {
    id: 7,
    name: '对接供应商',
    provider_key: 'zjmf_finance_api',
    provider_label: 'ZJMF 财务',
    status: 1,
    connection: { base_url: 'https://upstream.example.test', base_url_configured: true, account_name: 'api-user' },
    credentials: { api_credential_configured: true, provider_values_configured: { api_key: true } },
    card: {
      provided: true,
      title: '对接供应商',
      subtitle: 'ZJMF 财务',
      status: { label: '正常', theme: 'success' },
      fields: [{ key: 'balance', label: '上游余额', value: '100.00' }],
      actions: [
        {
          key: 'batch-connect',
          label: '批量对接',
          action: 'supplier.batch_connect',
          request_action: 'server.supplier.bulk_connect',
        },
      ],
    },
  },
];

async function mockAdminApi(page: Page, products: readonly Record<string, unknown>[] = REMOTE_PRODUCTS) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'suppliers-sort-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'sort-test', nickname: 'sort-test', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/suppliers/provider-types')) {
      return respond([{ value: 'zjmf_finance_api', label: 'ZJMF 财务', supplier_form: { fields: [], help: '' } }]);
    }
    if (url.pathname.endsWith('/suppliers/summary')) {
      return respond({ total: 1, active: 1, inactive: 0 });
    }
    if (/\/suppliers\/\d+\/products$/.test(url.pathname)) {
      return respond({ products });
    }
    if (url.pathname.endsWith('/suppliers') && method === 'GET') {
      return respond({ list: SUPPLIERS, total: 1, page: 1, page_size: 20 });
    }
    if (url.pathname.endsWith('/product-groups/tree')) {
      return respond({ tree: LOCAL_GROUPS });
    }
    if (url.pathname.endsWith('/products') && method === 'GET') {
      return respond({ list: [], total: 0, page: 1, page_size: 100 });
    }

    return respond({});
  });
}

/** 打开批量对接弹窗：商品页按 tab 切到供应商，再点卡片上的「批量对接」 */
async function openBatchDialog(page: Page) {
  await page.goto('/admin/products?tab=suppliers', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: '批量对接' }).first().click();
  const dialog = page.locator('.t-dialog').filter({ has: page.locator('.supplier-batch-transfer') });
  await expect(dialog).toBeVisible();

  return dialog;
}

test('左栏默认按上游排序字段展示，可切回按 ID', async ({ page }) => {
  await mockAdminApi(page);
  const dialog = await openBatchDialog(page);

  const leftPanel = dialog.locator('.supplier-batch-panel').first();
  const productNames = () => leftPanel.locator('.supplier-tree-product > strong').allInnerTexts();
  const groupNames = () => leftPanel.locator('.supplier-tree-node--group .supplier-tree-node__label').allInnerTexts();

  await expect(leftPanel.locator('.supplier-tree-node--product')).toHaveCount(4);
  // 默认「魔方排序」：分组 10 在前，组内 order 1 在 order 2 之前——两块都与 ID 顺序相反
  expect(await groupNames()).toEqual(['云服务器', '虚拟主机']);
  expect(await productNames()).toEqual(['香港标准', '香港轻量', '虚拟主机专业版', '虚拟主机基础版']);

  const sortSwitch = leftPanel.locator('.supplier-batch-sort .t-radio-button');
  await expect(sortSwitch).toHaveCount(2);
  await expect(sortSwitch.nth(0)).toHaveClass(/t-is-checked/);

  // 第一个选项是「魔方排序」，第二个是「按 ID」——用位置而不是文案定位，避免与文案改动耦合
  await sortSwitch.nth(1).click();
  await expect.poll(groupNames).toEqual(['虚拟主机', '云服务器']);
  await expect.poll(productNames).toEqual(['虚拟主机基础版', '虚拟主机专业版', '香港轻量', '香港标准']);
  await expect(sortSwitch.nth(1)).toHaveClass(/t-is-checked/);

  // 切换结果记住在 localStorage，下次打开弹窗仍按「按 ID」
  expect(await page.evaluate(() => window.localStorage.getItem('turaidc:upstream-product-sort'))).toBe('legacy');
});

test('上游没有排序字段时禁用「魔方排序」，左栏按 ID 展示', async ({ page }) => {
  await mockAdminApi(page, REMOTE_PRODUCTS_WITHOUT_SORT);
  const dialog = await openBatchDialog(page);

  const leftPanel = dialog.locator('.supplier-batch-panel').first();
  const sortSwitch = leftPanel.locator('.supplier-batch-sort .t-radio-button');
  await expect(sortSwitch).toHaveCount(2);
  await expect(sortSwitch.nth(0).locator('input')).toBeDisabled();

  // 没有排序字段时左栏按 ID 展示
  const names = await leftPanel.locator('.supplier-tree-product > strong').allInnerTexts();
  expect(names).toEqual(['虚拟主机基础版', '虚拟主机专业版', '香港轻量', '香港标准']);
});
