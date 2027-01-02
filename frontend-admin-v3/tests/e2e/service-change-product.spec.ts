import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端实例详情「修改商品」入口与对话框回归。
 *
 * 这是本地改绑：不调用上游、不产生账单，只改实例商品归属/展示与续费价。
 * 用 page.route 模拟后端契约（PUT /v2/admin/users/{user}/services/{service}/product），
 * 锚住这些行为：
 *  1) 入口只在当前详情有商品 ID 时出现，不依赖上游能力（actions.reinstall=false 仍可用）；
 *  2) 弹窗按当前商品的 product_group_id（third_product_group_id）拉同分组商品，
 *     只列出同组、启用、未删除、pay_type=recurring、非当前商品的候选；
 *  3) 默认勾选同步续费价，提交体带 expected_product_id 防并发；取消勾选后 sync_renew_pricing=false；
 *  4) 必须勾选「已在上游后台调整规格」确认才能提交；
 *  5) 成功后提示、关闭弹窗并刷新详情；409/422 时弹窗保留并显示后端错误。
 */

const USER_ID = 1;
const SERVICE_ID = 4146;
const DETAIL_PATH = `/v2/admin/users/${USER_ID}/services/${SERVICE_ID}`;
const PUT_PATHNAME = `/api${DETAIL_PATH}/product`;

interface ProductFixture {
  name: string;
  monthly: string;
  groupId: number;
  groupName: string;
  status: number;
  lifecycle: 'active' | 'deleted';
  payType: string;
}

const PRODUCTS: Record<number, ProductFixture> = {
  2549: {
    name: '4核8G20Mbps',
    monthly: '25.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'active',
    payType: 'recurring',
  },
  2552: {
    name: '16核16G20Mbps',
    monthly: '50.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'active',
    payType: 'recurring',
  },
  2558: {
    name: '8核16G30Mbps',
    monthly: '40.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'active',
    payType: 'recurring',
  },
  2553: {
    name: '停售商品',
    monthly: '30.00',
    groupId: 2005,
    groupName: '标准型',
    status: 0,
    lifecycle: 'active',
    payType: 'recurring',
  },
  2554: {
    name: '已删除商品',
    monthly: '35.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'deleted',
    payType: 'recurring',
  },
  2555: {
    name: '免费领取商品',
    monthly: '0.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'active',
    payType: 'free',
  },
  2556: {
    name: '一次性买断商品',
    monthly: '0.00',
    groupId: 2005,
    groupName: '标准型',
    status: 1,
    lifecycle: 'active',
    payType: 'onetime',
  },
  2560: {
    name: '跨分组商品',
    monthly: '99.00',
    groupId: 2006,
    groupName: '高防型',
    status: 1,
    lifecycle: 'active',
    payType: 'recurring',
  },
};

interface BoundProduct {
  id: number;
  name: string;
  monthly: string;
}

interface PutOutcome {
  status: number;
  body: Record<string, unknown>;
}

interface MockOptions {
  /** 详情里当前商品 ID；0 表示详情没有商品（入口应隐藏） */
  initialProductId?: number;
  /** 商品列表接口返回的商品 ID 顺序；默认包含同组与跨组的全部样本 */
  listIds?: number[];
  /** 实例 config 接口响应；CDN 形态需要返回 console_template=cdn */
  config?: Record<string, unknown>;
  /** 自定义 PUT 结果；返回 undefined 或 2xx 走成功分支 */
  onPut?: (body: Record<string, unknown>) => PutOutcome | undefined;
}

interface MockState {
  putCalls: Array<{ url: string; body: Record<string, unknown> }>;
  detailCalls: number;
  productDetailIds: number[];
  listQueries: Array<Record<string, string>>;
}

function serviceDetail(product: BoundProduct, template: 'compute' | 'cdn'): Record<string, unknown> {
  const isCdn = template === 'cdn';
  return {
    id: SERVICE_ID,
    user_id: USER_ID,
    name: 'ser930090252',
    custom_service_name: 'ser930090252',
    product_display_name: product.name,
    product: {
      id: product.id,
      name: product.name,
      display_name: product.name,
      type: isCdn ? 'cdn' : 'cloud',
      type_label: isCdn ? 'CDN' : '云服务器',
      catalog_type: isCdn ? 'cdn' : 'cloud',
      console_template: template,
    },
    machine_category: isCdn ? { key: 'cdn', label: 'CDN' } : { key: 'cloud', label: '云服务器' },
    console_template: template,
    status: 1,
    status_label: '运行中',
    billing_cycle: 'monthly',
    billing_cycle_label: '月付',
    amount: product.monthly,
    expires_at: '2027-12-31 00:00:00',
    connection: { hostname: 'ser930090252.example.com', dedicated_ip: '203.0.113.10', internal_ip: '', port: 22 },
    // 上游不可用场景：没有 host_id、reinstall=false，但「修改商品」仍应可用
    upstream: { provider_key: 'zjmf', host_id: 0, status: '' },
    actions: { refresh: true, reinstall: false, rescue: false },
  };
}

function summaryItem(id: number, product: ProductFixture): Record<string, unknown> {
  return {
    id,
    name: product.name,
    display_name: product.name,
    product_spec_display: product.name,
    product_display_name: product.name,
    effective_product_group_id: product.groupId,
    third_product_group_id: product.groupId,
    first_product_group_id: 100,
    first_product_group_name: '云服务器',
    second_product_group_id: 1000,
    second_product_group_name: '香港',
    third_product_group_name: product.groupName,
    effective_product_group_full_name: `云服务器 / 香港 / ${product.groupName}`,
    primary_price: { cycle: 'monthly', amount: product.monthly },
    monthly_price: product.monthly,
    status: product.status,
    is_deleted: product.lifecycle === 'deleted',
    lifecycle_status: product.lifecycle,
  };
}

function productDetailPayload(id: number, product: ProductFixture): Record<string, unknown> {
  const monthly = Number(product.monthly);
  return {
    product: {
      id,
      display: {
        display_name: product.name,
        product_spec_display: product.name,
        custom_display_name: '',
        cpu_memory_display: '',
        combined_display_name: product.name,
        description: '',
        remark: '',
      },
      classification: {
        product_type: 'cloud',
        product_type_label: '云服务器',
        first_product_group_id: 100,
        first_product_group_name: '云服务器',
        second_product_group_id: 1000,
        second_product_group_name: '香港',
        third_product_group_id: product.groupId,
        third_product_group_name: product.groupName,
        effective_product_group_id: product.groupId,
        effective_product_group_level: 3,
        category_full_name: `云服务器 / 香港 / ${product.groupName}`,
      },
      pricing: {
        items: {
          monthly: product.monthly,
          quarterly: (monthly * 3).toFixed(2),
          semiannually: (monthly * 6).toFixed(2),
          annually: (monthly * 12).toFixed(2),
        },
        primary_price: { cycle: 'monthly', amount: product.monthly },
        setup_fee: '0.00',
        setup_fees: {},
      },
      configuration: { console_template: 'compute', config_options: [], cpu_model: '', cpu_turbo: '' },
      purchase_requirements: { require_verification: false, require_phone: false },
      provisioning: { stock: -1, auto_setup: 0, allow_qty: false },
      pay_type: product.payType,
      lifecycle: {
        status: product.status,
        lifecycle_status: product.lifecycle,
        deleted_at: product.lifecycle === 'deleted' ? '2026-01-01 00:00:00' : null,
        sort_order: 0,
      },
      timestamps: { created_at: '2026-01-01 00:00:00', updated_at: '2026-01-01 00:00:00' },
    },
  };
}

/**
 * 接管 /api/v2/admin：实例详情/连接/能力按需应答，商品列表与商品详情按样本返回，
 * 其余回空对象（与 service-host-config.spec.ts 的既有 mock 方式一致）。
 */
async function mockAdminApi(page: Page, options: MockOptions = {}): Promise<MockState> {
  const template: 'compute' | 'cdn' = options.config?.console_template === 'cdn' ? 'cdn' : 'compute';
  const initialId = options.initialProductId ?? 2549;
  const initialFixture = PRODUCTS[initialId];
  let bound: BoundProduct = {
    id: initialId,
    name: initialFixture?.name || '',
    monthly: initialFixture?.monthly || '0.00',
  };

  const state: MockState = { putCalls: [], detailCalls: 0, productDetailIds: [], listQueries: [] };

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'service-product-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route) => {
    const request = route.request();
    const url = new URL(request.url());
    const pathname = url.pathname.replace(/^\/api/, '');
    const method = request.method();
    const respond = (data: unknown, message?: string) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, message, data }) });

    if (pathname.endsWith('/auth/info')) {
      return respond({
        admin: { id: 1, username: 'service-product', nickname: 'service-product', permissions: ['*'] },
      });
    }

    if (pathname === '/v2/admin/products' && method === 'GET') {
      state.listQueries.push(Object.fromEntries(url.searchParams.entries()));
      const ids = options.listIds ?? [2549, 2552, 2558, 2553, 2554, 2555, 2556, 2560];
      const list = ids.map((id) => summaryItem(id, PRODUCTS[id]));
      return respond({ list, total: list.length, page: 1, page_size: 100 });
    }

    const productMatch = pathname.match(/^\/v2\/admin\/products\/(\d+)$/);
    if (productMatch && method === 'GET') {
      const id = Number(productMatch[1]);
      state.productDetailIds.push(id);
      const product = PRODUCTS[id];
      if (!product) {
        return route.fulfill({
          status: 404,
          contentType: 'application/json',
          body: JSON.stringify({ code: 40400, message: '商品不存在' }),
        });
      }
      return respond(productDetailPayload(id, product));
    }

    if (pathname === `${DETAIL_PATH}/product` && method === 'PUT') {
      const body = (request.postDataJSON() || {}) as Record<string, unknown>;
      state.putCalls.push({ url: request.url(), body });
      const outcome = options.onPut?.(body);
      if (outcome && outcome.status >= 400) {
        return route.fulfill({
          status: outcome.status,
          contentType: 'application/json',
          body: JSON.stringify(outcome.body),
        });
      }
      const targetId = Number(body.product_id || 0);
      const target = PRODUCTS[targetId];
      if (target) {
        bound = { id: targetId, name: target.name, monthly: target.monthly };
      }
      return respond({ service: serviceDetail(bound, template) }, '实例商品已更新');
    }

    if (pathname === DETAIL_PATH && method === 'GET') {
      state.detailCalls += 1;
      return respond(serviceDetail(bound, template));
    }
    if (pathname === `${DETAIL_PATH}/config`) return respond(options.config || {});
    if (pathname === `${DETAIL_PATH}/remote-status`) return respond({});
    if (pathname === `${DETAIL_PATH}/console/capabilities`) return respond({ supported: false, fetchable: false });
    if (pathname === `${DETAIL_PATH}/console/tickets`) return respond({ ticket: 'ticket-1' });
    if (pathname === `${DETAIL_PATH}/connection`) return respond({});

    return respond({});
  });

  return state;
}

async function openDetail(page: Page, options: MockOptions = {}) {
  const state = await mockAdminApi(page, options);
  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.drawer-actions')).toBeVisible({ timeout: 15000 });
  return state;
}

function entryButton(page: Page) {
  return page.locator('.drawer-actions').getByRole('button', { name: '修改商品', exact: true });
}

/** 只认本弹窗：确认按钮文案「确认修改商品」是它独有的 */
function productDialog(page: Page) {
  return page.locator('.t-dialog').filter({ hasText: '确认修改商品' }).first();
}

function syncCheckbox(dialog: ReturnType<typeof productDialog>) {
  return dialog.locator('.t-checkbox').filter({ hasText: '同步续费价' });
}

function upstreamCheckbox(dialog: ReturnType<typeof productDialog>) {
  return dialog.locator('.t-checkbox').filter({ hasText: '我已在供应商后台' });
}

async function openProductDialog(page: Page) {
  await entryButton(page).click();
  const dialog = productDialog(page);
  await expect(dialog).toBeVisible({ timeout: 10000 });
  return dialog;
}

/** 打开下拉并返回当前可见的选项文案（t-select 弹层挂在 body 上） */
async function openOptions(page: Page, dialog: ReturnType<typeof productDialog>): Promise<string[]> {
  await dialog.locator('.t-select').first().click();
  const options = page.locator('.t-popup:visible .t-select-option');
  await expect(options.first()).toBeVisible({ timeout: 10000 });
  const texts = await options.allInnerTexts();
  return texts.map((text) => text.replace(/\s+/g, ' ').trim());
}

async function chooseTarget(page: Page, dialog: ReturnType<typeof productDialog>, label: string) {
  await dialog.locator('.t-select').first().click();
  const option = page.locator('.t-popup:visible .t-select-option').filter({ hasText: label }).first();
  await expect(option).toBeVisible({ timeout: 10000 });
  await option.click();
}

test.describe('实例详情 · 修改商品', () => {
  test('上游能力不可用时仍显示入口；详情没有商品 ID 时不显示', async ({ page }) => {
    await openDetail(page);
    // actions.reinstall=false → 依赖上游的「改配」入口不出现
    await expect(page.locator('.drawer-actions').getByRole('button', { name: '改配', exact: true })).toHaveCount(0);
    await expect(entryButton(page)).toBeVisible();
  });

  test('当前商品 ID 为 0 时不显示修改商品入口', async ({ page }) => {
    await openDetail(page, { initialProductId: 0 });
    await expect(page.locator('.drawer-actions')).toBeVisible();
    await expect(entryButton(page)).toHaveCount(0);
  });

  test('只列同分组可用候选；默认同步续费价提交并刷新详情', async ({ page }) => {
    const state = await openDetail(page);
    const dialog = await openProductDialog(page);

    // 当前实例信息
    await expect(dialog).toContainText('ser930090252');
    await expect(dialog).toContainText('#4146');
    await expect(dialog).toContainText('#2549');
    await expect(dialog).toContainText('4核8G20Mbps');
    await expect(dialog).toContainText('云服务器 / 香港 / 标准型（#2005）');
    await expect(dialog).toContainText('月付');
    await expect(dialog).toContainText('¥25.00');

    // 等候选加载完成：默认不选中，不显示价格对比
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });
    await expect(dialog.locator('.product-compare')).toHaveCount(0);

    // 按当前商品分组拉列表，且只对同组候选逐个取详情
    expect(state.listQueries[0]).toMatchObject({
      third_product_group_id: '2005',
      status: '1',
      lifecycle_status: 'active',
      page_size: '100',
    });
    expect(state.productDetailIds).toContain(2549);
    expect(state.productDetailIds).not.toContain(2560);
    expect(state.productDetailIds).not.toContain(2553);
    expect(state.productDetailIds).not.toContain(2554);

    // 下拉只出现同组、启用、未删除、周期订阅、非当前商品的候选
    const optionTexts = await openOptions(page, dialog);
    expect(optionTexts).toEqual(['#2552 16核16G20Mbps（月付 ¥50.00）', '#2558 8核16G30Mbps（月付 ¥40.00）']);
    for (const hidden of ['2549', '2553', '2554', '2555', '2556', '2560']) {
      expect(optionTexts.join('|')).not.toContain(hidden);
    }

    await page.locator('.t-popup:visible .t-select-option').filter({ hasText: '#2552' }).first().click();

    // 选中后展示月付与当前周期标价对比
    const compare = dialog.locator('.product-compare');
    await expect(compare).toBeVisible();
    await expect(compare).toContainText('月付标价：当前 ¥25.00 → 目标 ¥50.00');
    await expect(compare).toContainText('当前计费周期（月付）标价：当前 ¥25.00 → 目标 ¥50.00');
    await expect(compare).toContainText('以上仅为商品标价对比');

    // 默认勾选同步续费价
    await expect(syncCheckbox(dialog)).toHaveClass(/t-is-checked/);
    await expect(dialog).toContainText('不直接套用商品各周期的单列标价');

    // 未确认上游调整时拦下，不发请求
    const confirmButton = dialog.getByRole('button', { name: '确认修改商品' });
    await confirmButton.click();
    await expect(
      page.locator('.t-message').filter({ hasText: '请先确认已在上游供应商后台完成规格调整' }),
    ).toBeVisible();
    expect(state.putCalls).toEqual([]);

    // 填写审计原因并确认已在上游调整规格
    const reason = '客户已付费升级规格，改绑到 16核16G20Mbps';
    await dialog.locator('textarea').fill(reason);
    await upstreamCheckbox(dialog).click();
    await expect(upstreamCheckbox(dialog)).toHaveClass(/t-is-checked/);

    const callsBeforeSubmit = state.detailCalls;
    await confirmButton.click();

    await expect.poll(() => state.putCalls.length, { message: '确认后应提交一次改绑请求' }).toBe(1);
    const call = state.putCalls[0];
    expect(new URL(call.url).pathname).toBe(PUT_PATHNAME);
    expect(call.body).toEqual({
      product_id: 2552,
      sync_renew_pricing: true,
      expected_product_id: 2549,
      reason,
    });

    // 成功提示、关闭弹窗、刷新详情（商品展示与金额按新商品返回）
    await expect(page.locator('.t-message').filter({ hasText: '实例商品已修改' })).toBeVisible();
    await expect(dialog).toBeHidden({ timeout: 10000 });
    await expect(page.locator('.console-header-card')).toContainText('16核16G20Mbps');
    await expect(page.locator('.console-header-card')).toContainText('ser930090252');
    await expect
      .poll(() => state.detailCalls, { message: '成功后应重新拉取实例详情' })
      .toBeGreaterThan(callsBeforeSubmit);
  });

  test('取消勾选同步续费价后提交 sync_renew_pricing=false，不填原因则不带 reason', async ({ page }) => {
    const state = await openDetail(page);
    const dialog = await openProductDialog(page);
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });

    await chooseTarget(page, dialog, '#2552');
    await expect(syncCheckbox(dialog)).toHaveClass(/t-is-checked/);
    await syncCheckbox(dialog).click();
    await expect(syncCheckbox(dialog)).not.toHaveClass(/t-is-checked/);
    await expect(dialog).toContainText('不勾选则保留原金额与原续费价（给客户按旧价续费）');

    await upstreamCheckbox(dialog).click();
    await dialog.getByRole('button', { name: '确认修改商品' }).click();

    await expect.poll(() => state.putCalls.length, { message: '应提交一次改绑请求' }).toBe(1);
    const call = state.putCalls[0];
    expect(new URL(call.url).pathname).toBe(PUT_PATHNAME);
    expect(call.body).toEqual({ product_id: 2552, sync_renew_pricing: false, expected_product_id: 2549 });
    expect('reason' in call.body).toBe(false);

    await expect(page.locator('.t-message').filter({ hasText: '实例商品已修改' })).toBeVisible();
    await expect(dialog).toBeHidden({ timeout: 10000 });
  });

  test('未选择目标商品时拦下并提示，不发请求', async ({ page }) => {
    const state = await openDetail(page);
    const dialog = await openProductDialog(page);
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });

    await dialog.getByRole('button', { name: '确认修改商品' }).click();
    await expect(page.locator('.t-message').filter({ hasText: '请选择要改绑的目标商品' })).toBeVisible();
    await expect(dialog).toBeVisible();
    expect(state.putCalls).toEqual([]);
  });

  test('同分组没有其它可用商品时显示空态说明', async ({ page }) => {
    // 列表里只有当前商品与不可用商品（停售/删除/非周期订阅/跨分组）
    await openDetail(page, { listIds: [2549, 2553, 2554, 2555, 2556, 2560] });
    const dialog = await openProductDialog(page);

    await expect(dialog.locator('.t-empty')).toBeVisible({ timeout: 10000 });
    await expect(dialog.locator('.t-empty')).toContainText('同分组下没有其它可选的启用商品');
    await expect(dialog.locator('.t-select')).toHaveCount(0);

    await dialog.getByRole('button', { name: '确认修改商品' }).click();
    await expect(page.locator('.t-message').filter({ hasText: '请选择要改绑的目标商品' })).toBeVisible();
  });

  test('后端返回 422 时弹窗不关闭并显示后端错误', async ({ page }) => {
    const backendMessage = '目标商品必须与当前商品属于同一分组';
    const state = await openDetail(page, {
      onPut: () => ({ status: 422, body: { code: 42200, message: backendMessage, data: null } }),
    });
    const dialog = await openProductDialog(page);
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });
    const callsBeforeSubmit = state.detailCalls;

    await chooseTarget(page, dialog, '#2552');
    await upstreamCheckbox(dialog).click();
    await dialog.getByRole('button', { name: '确认修改商品' }).click();

    await expect.poll(() => state.putCalls.length).toBe(1);
    await expect(page.locator('.t-message').filter({ hasText: backendMessage })).toBeVisible();
    await expect(dialog).toBeVisible();
    // 失败不刷新详情，运营可就地改选
    expect(state.detailCalls).toBe(callsBeforeSubmit);
  });

  test('后端返回 409（商品已被并发修改）时弹窗不关闭并显示后端错误', async ({ page }) => {
    const backendMessage = '实例商品已发生变化，请刷新详情后重试';
    const state = await openDetail(page, {
      onPut: () => ({ status: 409, body: { code: 40900, message: backendMessage, data: null } }),
    });
    const dialog = await openProductDialog(page);
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });

    await chooseTarget(page, dialog, '#2558');
    await upstreamCheckbox(dialog).click();
    await dialog.getByRole('button', { name: '确认修改商品' }).click();

    await expect.poll(() => state.putCalls.length).toBe(1);
    expect(state.putCalls[0].body).toMatchObject({ product_id: 2558, expected_product_id: 2549 });
    await expect(page.locator('.t-message').filter({ hasText: backendMessage })).toBeVisible();
    await expect(dialog).toBeVisible();
  });

  test('CDN 控制台同样提供「修改商品」入口并可打开弹窗', async ({ page }) => {
    const state = await openDetail(page, {
      config: { console_template: 'cdn', product_type: 'cdn', product: { console_template: 'cdn' } },
    });

    await expect(page.locator('.cdn-console .drawer-actions')).toBeVisible({ timeout: 15000 });
    await expect(entryButton(page)).toBeVisible();

    const dialog = await openProductDialog(page);
    await expect(dialog).toContainText('#2549');
    await expect(dialog.locator('.t-select')).toBeVisible({ timeout: 10000 });
    const optionTexts = await openOptions(page, dialog);
    expect(optionTexts).toEqual(['#2552 16核16G20Mbps（月付 ¥50.00）', '#2558 8核16G30Mbps（月付 ¥40.00）']);

    await page.locator('.t-popup:visible .t-select-option').filter({ hasText: '#2552' }).first().click();
    await upstreamCheckbox(dialog).click();
    await dialog.getByRole('button', { name: '确认修改商品' }).click();

    await expect.poll(() => state.putCalls.length).toBe(1);
    expect(new URL(state.putCalls[0].url).pathname).toBe(PUT_PATHNAME);
    expect(state.putCalls[0].body).toEqual({ product_id: 2552, sync_renew_pricing: true, expected_product_id: 2549 });
    await expect(dialog).toBeHidden({ timeout: 10000 });
    await expect(page.locator('.cdn-console .console-header-card')).toContainText('16核16G20Mbps');
  });
});
