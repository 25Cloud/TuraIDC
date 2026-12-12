import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

// 上游商品：同一 L1「云服务器」下 2 个未对接 + 1 个已对接，另有一个 L2「美国」下的未对接商品，
// 用来验证「L1 全选」会把嵌套 L2 的商品一起选上、并跳过已对接的。
const REMOTE_PRODUCTS = [
  { id: 101, name: '香港轻量', is_connected: false, remote_group_path: ['云服务器'] },
  { id: 102, name: '香港标准', is_connected: false, remote_group_path: ['云服务器'] },
  { id: 103, name: '香港已对接', is_connected: true, remote_group_path: ['云服务器'] },
  { id: 201, name: '美国轻量', is_connected: false, remote_group_path: ['云服务器', '美国'] },
];

// 本地分类：L1「云服务器」→ L2「轻量应用」（无子级，可作为对接目标）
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

interface MockOptions {
  onSubmit?: (body: unknown) => void;
  /** 覆盖对接结果，用来模拟「全部跳过」（线上真实遇到过：上游商品没有基础价） */
  taskResult?: Record<string, unknown>;
}

async function mockAdminApi(page: Page, options: MockOptions = {}) {
  const { onSubmit, taskResult } = options;

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'suppliers-batch-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'batch-test', nickname: 'batch-test', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/suppliers/provider-types')) {
      return respond([{ value: 'zjmf_finance_api', label: 'ZJMF 财务', supplier_form: { fields: [], help: '' } }]);
    }
    if (url.pathname.endsWith('/suppliers/summary')) {
      return respond({ total: 1, active: 1, inactive: 0 });
    }
    if (/\/suppliers\/\d+\/products$/.test(url.pathname)) {
      return respond({ products: REMOTE_PRODUCTS });
    }
    if (/\/suppliers\/\d+\/tasks$/.test(url.pathname) && method === 'POST') {
      onSubmit?.(route.request().postDataJSON());
      return respond({
        id: 1,
        status: 'success',
        detail: {
          type: 'bulk_connect',
          result: taskResult ?? { created_count: 3, updated_count: 0, skipped_count: 0 },
        },
      });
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
  // 用「未对接/未连接 双栏」容器定位，不依赖标题文案
  const dialog = page.locator('.t-dialog').filter({ has: page.locator('.supplier-batch-transfer') });
  await expect(dialog).toBeVisible();

  return dialog;
}

test('左侧可按 L1 分组一次全选，已对接商品不参与', async ({ page }) => {
  await mockAdminApi(page);
  const dialog = await openBatchDialog(page);

  // 左栏首行是 L1「云服务器」，它的分组复选框覆盖 3 个未对接商品（含嵌套 L2「美国」下的那个）
  const groupRow = dialog.locator('.supplier-batch-panel').first().locator('.supplier-tree-node--group').first();
  const groupCheckbox = groupRow.locator('.supplier-tree-group-checkbox');
  await expect(groupCheckbox).toBeVisible();

  await groupCheckbox.click();
  await expect(dialog).toContainText('已选 3');
  await expect(groupCheckbox).toHaveClass(/t-is-checked/);

  // 再点一次取消整组
  await groupCheckbox.click();
  await expect(dialog).toContainText('已选 0');
});

test('右侧默认折叠，且对接完成后不重置折叠状态', async ({ page }) => {
  const payloads: unknown[] = [];
  await mockAdminApi(page, { onSubmit: (body) => payloads.push(body) });
  const dialog = await openBatchDialog(page);

  const localPanel = dialog.locator('.supplier-batch-panel').nth(1);
  // 默认折叠：L1 可见，二级分类「轻量应用」不可见
  await expect(localPanel).toContainText('云服务器');
  await expect(localPanel).not.toContainText('轻量应用');

  // 展开 L1 才能选到二级作为对接目标
  await localPanel.locator('.supplier-tree-toggle').first().click();
  await expect(localPanel).toContainText('轻量应用');
  await localPanel.getByRole('button', { name: /轻量应用/ }).click();

  // 左栏整组全选后提交
  const groupCheckbox = dialog
    .locator('.supplier-batch-panel')
    .first()
    .locator('.supplier-tree-node--group')
    .first()
    .locator('.supplier-tree-group-checkbox');
  await groupCheckbox.click();
  await dialog.getByRole('button', { name: '执行对接' }).click();

  await expect(page.locator('.t-message').filter({ hasText: '批量对接完成' })).toBeVisible();

  // 提交载荷只带未对接商品（101/102/201），已对接的 103 不出现；顺序按树的行序，这里不比顺序
  expect(payloads).toHaveLength(1);
  const body = payloads[0] as { payload?: { product_ids?: number[] } };
  expect([...(body.payload?.product_ids || [])].sort((a, b) => a - b)).toEqual([101, 102, 201]);

  // 刷新后不重置：之前展开的 L1 仍然展开（新数据不把折叠状态推平，也不把用户展开的收回）
  await expect(localPanel).toContainText('轻量应用');
});

test('全部跳过时不弹「完成」，并列出跳过原因', async ({ page }) => {
  await mockAdminApi(page, {
    taskResult: {
      created_count: 0,
      updated_count: 0,
      skipped_count: 1,
      skipped_items: [
        {
          upstream_product_id: 1638,
          supplier_display_name: '香港CN2虚拟主机-弹性',
          reason: '上游未返回可导入售价（该商品可能按配置项计价或未在上游设置基础价）',
        },
      ],
    },
  });
  const dialog = await openBatchDialog(page);

  // 先选对接目标（右侧 L1 展开后点 L2），否则提交会被前置校验挡住
  const localPanel = dialog.locator('.supplier-batch-panel').nth(1);
  await localPanel.locator('.supplier-tree-toggle').first().click();
  await localPanel.getByRole('button', { name: /轻量应用/ }).click();

  const groupCheckbox = dialog
    .locator('.supplier-batch-panel')
    .first()
    .locator('.supplier-tree-node--group')
    .first()
    .locator('.supplier-tree-group-checkbox');
  await groupCheckbox.click();
  await dialog.getByRole('button', { name: '执行对接' }).click();

  // 关键：没有任何新增/更新时不能弹成功
  await expect(page.locator('.t-message').filter({ hasText: '未新增商品' })).toBeVisible();
  await expect(page.locator('.t-message').filter({ hasText: '批量对接完成' })).toHaveCount(0);

  // 跳过明细与原因直接摊在结果区
  await expect(dialog.locator('.supplier-batch-result__skipped')).toContainText('香港CN2虚拟主机-弹性');
  await expect(dialog.locator('.supplier-batch-result__skipped')).toContainText('上游未返回可导入售价');
});

test('分组模式：按上游 L2 分组提交 groups 载荷，不必先建分类', async ({ page }) => {
  const payloads: unknown[] = [];
  await mockAdminApi(page, { onSubmit: (body) => payloads.push(body) });
  const dialog = await openBatchDialog(page);

  // 切到分组模式：右栏只允许选 L1，且自动落到第一个 L1（不需要用户再点二级）
  // TDesign 的 radio-button 真实 input 是隐藏的，要点可见的 label 文本
  await dialog.locator('.supplier-batch-mode').getByText('按上游分组自动建分类').click();

  // 分组全选只针对 L2「美国」那一个分组（L1「云服务器」下的 3 个商品不动）
  const remotePanel = dialog.locator('.supplier-batch-panel').first();
  const usaGroupRow = remotePanel.locator('.supplier-tree-node--group').filter({ hasText: '美国' }).first();
  await usaGroupRow.locator('.supplier-tree-group-checkbox').click();

  // 勾选后才会有「将创建 N 个二级分类」的预告
  await expect(dialog).toContainText('将创建 1 个二级分类');

  await dialog.getByRole('button', { name: '执行对接' }).click();

  expect(payloads).toHaveLength(1);
  const body = payloads[0] as { payload?: { groups?: Array<Record<string, unknown>>; product_ids?: number[] } };
  // 分组模式只提交 groups，不提交扁平 product_ids
  expect(body.payload?.product_ids).toEqual([]);
  expect(body.payload?.groups).toHaveLength(1);
  expect(body.payload?.groups?.[0]).toMatchObject({
    group_name: '美国',
    product_ids: [201],
  });
});
