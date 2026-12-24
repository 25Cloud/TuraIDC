import type { Locator, Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 商品目录四处拖动排序的回归：
 * - 实时让位后指针底下往往就是被拖行自己，松手必须提交预览顺序（以前 drop 落回自身被忽略，刷新就还原）。
 * - 一级分组条 / 分类树 / 商品卡片 / 商品表格四处都必须有换位动画（FLIP）。
 * - 列表式商品整行都是落点（以前只有 name 单元格响应 dragover）。
 */

interface ProductTypeItem {
  value: string;
  label: string;
  usage_count: number;
  product_type: string;
}

interface ProductItem {
  id: number;
  name: string;
  status: number;
  lifecycle_status: string;
  monthly_price: string;
  stock: number;
}

interface DragSortState {
  types: ProductTypeItem[];
  secondOrder: number[];
  thirdOrder: Record<number, number[]>;
  products: ProductItem[];
  requests: Array<{ url: string; body: Record<string, unknown> }>;
}

interface FlipCall {
  flipId: string | null;
  transform: string;
}

const INITIAL_TYPES: ProductTypeItem[] = [
  { value: 'vps', label: '云服务器', usage_count: 10, product_type: 'cloud_server' },
  { value: 'dedicated', label: '游戏云', usage_count: 5, product_type: 'game_cloud' },
  { value: 'cdn', label: 'CDN', usage_count: 2, product_type: 'cdn' },
];

const INITIAL_PRODUCTS: ProductItem[] = [
  { id: 11, name: '香港轻量', status: 1, lifecycle_status: 'active', monthly_price: '9.90', stock: 10 },
  { id: 12, name: '香港标准', status: 1, lifecycle_status: 'active', monthly_price: '19.90', stock: 10 },
  { id: 13, name: '香港旗舰', status: 1, lifecycle_status: 'active', monthly_price: '39.90', stock: 10 },
  { id: 14, name: '香港至尊', status: 1, lifecycle_status: 'active', monthly_price: '59.90', stock: 10 },
];

const SECOND_GROUPS = [
  { id: 31, name: '香港', thirds: [301, 302] },
  { id: 33, name: '日本', thirds: [331, 332] },
  { id: 35, name: '美国', thirds: [351, 352] },
  { id: 41, name: '游戏', thirds: [] as number[] },
];
const THIRD_NAMES: Record<number, string> = {
  301: '香港A',
  302: '香港B',
  331: '日本A',
  332: '日本B',
  351: '美国A',
  352: '美国B',
};

function createState(): DragSortState {
  return {
    types: INITIAL_TYPES.map((item) => ({ ...item })),
    secondOrder: SECOND_GROUPS.map((group) => group.id),
    thirdOrder: Object.fromEntries(SECOND_GROUPS.map((group) => [group.id, [...group.thirds]])),
    products: INITIAL_PRODUCTS.map((item) => ({ ...item })),
    requests: [],
  };
}

function buildCategoryTree(state: DragSortState) {
  const groupById = new Map(SECOND_GROUPS.map((group) => [group.id, group]));
  return [
    {
      id: 52,
      name: '云服务器',
      level: 1,
      product_type: 'cloud_server',
      first_product_group_id: 52,
      first_product_group_code: 'vps',
      effective_product_group_id: 52,
      effective_product_group_level: 1,
      status: 1,
      sort_order: 1,
      children: state.secondOrder.map((secondId, secondIndex) => ({
        id: secondId,
        name: groupById.get(secondId)?.name ?? '',
        parent_id: 52,
        level: 2,
        product_type: 'cloud_server',
        first_product_group_id: 52,
        first_product_group_code: 'vps',
        second_product_group_id: secondId,
        effective_product_group_id: secondId,
        effective_product_group_level: 2,
        status: 1,
        sort_order: secondIndex + 1,
        children: (state.thirdOrder[secondId] ?? []).map((thirdId, thirdIndex) => ({
          id: thirdId,
          name: THIRD_NAMES[thirdId] ?? '',
          parent_id: secondId,
          level: 3,
          product_type: 'cloud_server',
          first_product_group_id: 52,
          first_product_group_code: 'vps',
          second_product_group_id: secondId,
          third_product_group_id: thirdId,
          effective_product_group_id: thirdId,
          effective_product_group_level: 3,
          status: 1,
          sort_order: thirdIndex + 1,
          children: [] as Array<Record<string, unknown>>,
        })),
      })),
    },
  ];
}

async function mockAdminApi(page: Page) {
  const state = createState();

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'product-catalog-drag-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));

    // 记录换位动画的调用：测试直接读这个数组断言「真的播了动画」，不依赖 220ms 的时序。
    const flipCalls: FlipCall[] = [];
    (window as unknown as { __flipCalls: FlipCall[] }).__flipCalls = flipCalls;
    const originalAnimate = Element.prototype.animate;
    Element.prototype.animate = function (
      this: Element,
      keyframes: Keyframe[] | PropertyIndexedKeyframes | null,
      options?: number | KeyframeAnimationOptions,
    ) {
      const animation = originalAnimate.call(this, keyframes, options);
      const frames = Array.isArray(keyframes) ? keyframes : [];
      const transform = frames.map((frame) => String((frame as Keyframe).transform ?? '')).join('|');
      if (transform.includes('translate(')) {
        flipCalls.push({ flipId: this.getAttribute('data-flip-id'), transform });
      }
      return animation;
    };
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'drag-sort', nickname: 'drag-sort', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/product-types') && method === 'GET') {
      return respond({ list: state.types });
    }
    if (url.pathname.endsWith('/product-types/reorders') && method === 'POST') {
      const body = route.request().postDataJSON() as { values?: string[] };
      state.requests.push({ url: url.pathname, body });
      const byValue = new Map(state.types.map((item) => [item.value, item]));
      state.types = (body.values ?? []).map((value) => byValue.get(value)).filter((item) => item !== undefined);
      return respond({});
    }
    if (url.pathname.endsWith('/product-groups/tree') && method === 'GET') {
      return respond({ tree: buildCategoryTree(state), total: 1 });
    }
    if (url.pathname.endsWith('/product-groups/reorders') && method === 'POST') {
      const body = route.request().postDataJSON() as Record<string, unknown>;
      state.requests.push({ url: url.pathname, body });
      if (Number(body.effective_product_group_level) === 2) {
        state.secondOrder = (body.second_product_group_ids as number[]) ?? state.secondOrder;
      } else if (Number(body.effective_product_group_level) === 3) {
        state.thirdOrder[Number(body.second_product_group_id)] = (body.third_product_group_ids as number[]) ?? [];
      }
      return respond({ updated_count: state.secondOrder.length });
    }
    if (url.pathname.endsWith('/products/sort-order') && method === 'POST') {
      const body = route.request().postDataJSON() as { product_ids?: number[] };
      state.requests.push({ url: url.pathname, body });
      const byId = new Map(state.products.map((item) => [item.id, item]));
      state.products = (body.product_ids ?? []).map((id) => byId.get(id)).filter((item) => item !== undefined);
      return respond({});
    }
    if (url.pathname.endsWith('/products') && method === 'GET') {
      return respond({ list: state.products, total: state.products.length, page: 1, page_size: 20 });
    }

    return respond({});
  });

  return state;
}

async function readFlipCalls(page: Page): Promise<FlipCall[]> {
  return page.evaluate(() => (window as unknown as { __flipCalls?: FlipCall[] }).__flipCalls ?? []);
}

/**
 * 模拟真人慢拖：鼠标分多步移动（每步等浏览器派发 dragover），而不是 Playwright 的 dragTo 一步到位。
 * 实时让位后指针会落到被拖行自己身上，这正是「松手没反应」的触发条件。
 */
async function dragSlowlyTo(page: Page, handle: Locator, point: { x: number; y: number }, steps = 24) {
  const box = await handle.boundingBox();
  if (!box) throw new Error('拖拽手柄不可见');
  const start = { x: box.x + box.width / 2, y: box.y + box.height / 2 };
  await page.mouse.move(start.x, start.y);
  await page.mouse.down();
  await page.waitForTimeout(30);
  await page.mouse.move(start.x, start.y + 4);
  for (let i = 1; i <= steps; i += 1) {
    await page.mouse.move(start.x + ((point.x - start.x) * i) / steps, start.y + ((point.y - start.y) * i) / steps);
    // 给浏览器留出派发 dragover + Vue 换位的时间；不等的话多步移动会被合并成一步，测不到实时让位。
    await page.waitForTimeout(40);
  }
  await page.mouse.move(point.x, point.y);
  await page.mouse.move(point.x, point.y + 1);
  await page.waitForTimeout(120);
}

function sortRequests(state: DragSortState, suffix: string) {
  return state.requests.filter((item) => item.url.endsWith(suffix));
}

test('分类树：慢拖让位后松手落在被拖行自身也提交排序，刷新后保持', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const tree = page.locator('.catalog-layout > .category-panel .category-tree');
  const names = () => tree.locator('.category-name').allTextContents();
  const rowByName = (name: string) =>
    tree
      .locator('.category-tree-row')
      .filter({ has: page.locator('.category-name', { hasText: new RegExp(`^${name}$`) }) })
      .first();

  await expect(tree.locator('.category-name')).toHaveText([
    '香港',
    '香港A',
    '香港B',
    '日本',
    '日本A',
    '日本B',
    '美国',
    '美国A',
    '美国B',
    '游戏',
  ]);

  const targetBox = await rowByName('美国A').boundingBox();
  if (!targetBox) throw new Error('目标分类行不可见');

  const requestPromise = page.waitForRequest(
    (request) => request.url().endsWith('/product-groups/reorders') && request.method() === 'POST',
  );
  await dragSlowlyTo(page, rowByName('香港').locator('.category-drag'), {
    x: targetBox.x + 120,
    y: targetBox.y + targetBox.height - 3,
  });

  // 拖动中已实时让位：香港被移到 美国 之后，子行跟着走。
  await expect
    .poll(names)
    .toEqual(['日本', '日本A', '日本B', '美国', '美国A', '美国B', '香港', '香港A', '香港B', '游戏']);
  // 换位动画必须真的发生（FLIP：对行元素调用 Web Animations animate，带 translate 关键帧）。
  await expect.poll(async () => (await readFlipCalls(page)).some((call) => call.flipId?.startsWith('cat-'))).toBe(true);

  await page.mouse.up();
  const request = await requestPromise;
  expect(request.postDataJSON()).toMatchObject({
    effective_product_group_level: 2,
    first_product_group_id: 52,
    second_product_group_ids: [33, 35, 31, 41],
  });

  // 提交成功后会回读服务端顺序：仍是拖动后的顺序（旧实现在这里根本没有发请求）。
  await expect
    .poll(names)
    .toEqual(['日本', '日本A', '日本B', '美国', '美国A', '美国B', '香港', '香港A', '香港B', '游戏']);
  expect(sortRequests(state, '/product-groups/reorders')).toHaveLength(1);

  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(page.locator('.catalog-layout > .category-panel .category-tree .category-name')).toHaveText([
    '日本',
    '日本A',
    '日本B',
    '美国',
    '美国A',
    '美国B',
    '香港',
    '香港A',
    '香港B',
    '游戏',
  ]);
});

test('一级分组条：慢拖换位有动画，松手提交 values 顺序并持久化', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const strip = page.locator('.type-strip');
  const typeButton = (value: string) => strip.locator(`[data-flip-id="type-${value}"]`);
  await expect(strip.locator('[data-flip-id]')).toHaveCount(3);

  const targetBox = await typeButton('dedicated').boundingBox();
  if (!targetBox) throw new Error('目标一级分组不可见');
  const requestPromise = page.waitForRequest(
    (request) => request.url().endsWith('/product-types/reorders') && request.method() === 'POST',
  );

  await dragSlowlyTo(page, typeButton('vps'), {
    x: targetBox.x + targetBox.width * 0.75,
    y: targetBox.y + targetBox.height / 2,
  });

  // 实时让位：云服务器 移到 游戏云 之后。
  await expect
    .poll(() => strip.locator('[data-flip-id]').evaluateAll((els) => els.map((el) => el.getAttribute('data-flip-id'))))
    .toEqual(['type-dedicated', 'type-vps', 'type-cdn']);
  await expect.poll(async () => (await readFlipCalls(page)).some((call) => call.flipId === 'type-vps')).toBe(true);

  await page.mouse.up();
  const request = await requestPromise;
  expect(request.postDataJSON()).toEqual({ values: ['dedicated', 'vps', 'cdn'] });
  await expect.poll(() => state.types.map((item) => item.value)).toEqual(['dedicated', 'vps', 'cdn']);
  await expect
    .poll(() => strip.locator('[data-flip-id]').evaluateAll((els) => els.map((el) => el.getAttribute('data-flip-id'))))
    .toEqual(['type-dedicated', 'type-vps', 'type-cdn']);
  expect(sortRequests(state, '/product-types/reorders')).toHaveLength(1);
});

test('商品卡片：慢拖让位有动画，松手提交当前页顺序', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
  await page.getByRole('button', { name: '卡片式' }).click();

  const cards = page.locator('.product-card-view .product-record-card');
  await expect(cards).toHaveCount(4);
  const targetBox = await cards.nth(3).boundingBox();
  if (!targetBox) throw new Error('目标商品卡片不可见');

  const requestPromise = page.waitForRequest(
    (request) => request.url().endsWith('/products/sort-order') && request.method() === 'POST',
  );
  await dragSlowlyTo(page, cards.first().locator('.product-record-drag'), {
    x: targetBox.x + targetBox.width / 2,
    y: targetBox.y + targetBox.height - 8,
  });

  await expect
    .poll(() => cards.locator('.product-record-title').allTextContents())
    .toEqual(['香港标准', '香港旗舰', '香港至尊', '香港轻量']);
  await expect.poll(async () => (await readFlipCalls(page)).some((call) => call.flipId === 'product-11')).toBe(true);

  await page.mouse.up();
  const request = await requestPromise;
  expect((request.postDataJSON() as { product_ids?: number[] }).product_ids).toEqual([12, 13, 14, 11]);
  await expect.poll(() => state.products.map((item) => item.id)).toEqual([12, 13, 14, 11]);
  await expect
    .poll(() => cards.locator('.product-record-title').allTextContents())
    .toEqual(['香港标准', '香港旗舰', '香港至尊', '香港轻量']);
});

test('商品表格：整行都是落点（指针移到价格列也换位），行有动画并提交排序', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const rows = page.locator('.product-table-card .t-table__body tr[data-flip-id]');
  await expect(rows).toHaveCount(4);
  // 表格行也带 data-flip-id，FLIP 才能量到前后位置。
  await expect(rows.nth(0)).toHaveAttribute('data-flip-id', 'product-11');

  const lastRow = rows.nth(3);
  const priceCell = lastRow.locator('td').nth(4);
  const targetBox = await priceCell.boundingBox();
  if (!targetBox) throw new Error('目标商品行不可见');
  // 落点故意放在价格列（不在 .product-name 内）：以前只有 name 单元格响应 dragover，这里会没反应。
  const point = { x: targetBox.x + targetBox.width / 2, y: targetBox.y + targetBox.height - 4 };

  const requestPromise = page.waitForRequest(
    (request) => request.url().endsWith('/products/sort-order') && request.method() === 'POST',
  );
  await dragSlowlyTo(page, rows.first().locator('.product-drag'), point);

  await expect
    .poll(() => rows.locator('.product-name-link').allTextContents())
    .toEqual(['香港标准', '香港旗舰', '香港至尊', '香港轻量']);
  await expect.poll(async () => (await readFlipCalls(page)).some((call) => call.flipId === 'product-11')).toBe(true);

  await page.mouse.up();
  const request = await requestPromise;
  expect((request.postDataJSON() as { product_ids?: number[] }).product_ids).toEqual([12, 13, 14, 11]);
  await expect.poll(() => state.products.map((item) => item.id)).toEqual([12, 13, 14, 11]);
  await expect
    .poll(() => rows.locator('.product-name-link').allTextContents())
    .toEqual(['香港标准', '香港旗舰', '香港至尊', '香港轻量']);
  expect(sortRequests(state, '/products/sort-order')).toHaveLength(1);
});

test('分类树：拖出分类树后松手按取消处理，还原原顺序且不发请求', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const tree = page.locator('.catalog-layout > .category-panel .category-tree');
  const names = () => tree.locator('.category-name').allTextContents();
  const initial = ['香港', '香港A', '香港B', '日本', '日本A', '日本B', '美国', '美国A', '美国B', '游戏'];
  await expect(tree.locator('.category-name')).toHaveText(initial);

  const hongKongRow = tree
    .locator('.category-tree-row')
    .filter({ has: page.locator('.category-name', { hasText: /^香港$/ }) })
    .first();
  const targetBox = await tree
    .locator('.category-tree-row')
    .filter({ has: page.locator('.category-name', { hasText: /^美国A$/ }) })
    .first()
    .boundingBox();
  if (!targetBox) throw new Error('目标分类行不可见');

  await dragSlowlyTo(page, hongKongRow.locator('.category-drag'), {
    x: targetBox.x + 120,
    y: targetBox.y + targetBox.height - 3,
  });
  // 预览已换位……
  await expect
    .poll(names)
    .toEqual(['日本', '日本A', '日本B', '美国', '美国A', '美国B', '香港', '香港A', '香港B', '游戏']);

  // ……但把指针拖出分类树再松手 = 取消：还原原顺序，不发排序请求。
  await page.mouse.move(1100, 120);
  await page.mouse.move(1120, 130);
  await page.waitForTimeout(80);
  await page.mouse.up();
  await expect.poll(names).toEqual(initial);
  expect(sortRequests(state, '/product-groups/reorders')).toHaveLength(0);
});

test('分类树：三级分组在同一二级分组内拖拽，提交 level=3 的 third_product_group_ids', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const tree = page.locator('.catalog-layout > .category-panel .category-tree');
  const names = () => tree.locator('.category-name').allTextContents();
  const rowByName = (name: string) =>
    tree
      .locator('.category-tree-row')
      .filter({ has: page.locator('.category-name', { hasText: new RegExp(`^${name}$`) }) })
      .first();

  const targetBox = await rowByName('香港B').boundingBox();
  if (!targetBox) throw new Error('目标三级分组不可见');
  const requestPromise = page.waitForRequest(
    (request) => request.url().endsWith('/product-groups/reorders') && request.method() === 'POST',
  );
  await dragSlowlyTo(page, rowByName('香港A').locator('.category-drag'), {
    x: targetBox.x + 120,
    y: targetBox.y + targetBox.height - 3,
  });
  await expect
    .poll(names)
    .toEqual(['香港', '香港B', '香港A', '日本', '日本A', '日本B', '美国', '美国A', '美国B', '游戏']);
  await expect.poll(async () => (await readFlipCalls(page)).some((call) => call.flipId === 'cat-3-3:301')).toBe(true);

  await page.mouse.up();
  const request = await requestPromise;
  expect(request.postDataJSON()).toMatchObject({
    effective_product_group_level: 3,
    second_product_group_id: 31,
    third_product_group_ids: [302, 301],
  });
  await expect
    .poll(names)
    .toEqual(['香港', '香港B', '香港A', '日本', '日本A', '日本B', '美国', '美国A', '美国B', '游戏']);
  expect(state.thirdOrder[31]).toEqual([302, 301]);
});

test('商品表格：拖到卡片的分页区域（表格宿主外）松手按取消还原，不发请求', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '这些用例按桌面商品目录布局（一级分组条/分类树/商品表格）断言');
  const state = await mockAdminApi(page);
  await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

  const rows = page.locator('.product-table-card .t-table__body tr[data-flip-id]');
  await expect(rows).toHaveCount(4);
  const initial = ['香港轻量', '香港标准', '香港旗舰', '香港至尊'];
  await expect(rows.locator('.product-name-link')).toHaveText(initial);

  const priceCell = rows.nth(3).locator('td').nth(4);
  const targetBox = await priceCell.boundingBox();
  if (!targetBox) throw new Error('目标商品行不可见');
  await dragSlowlyTo(page, rows.first().locator('.product-drag'), {
    x: targetBox.x + targetBox.width / 2,
    y: targetBox.y + targetBox.height - 4,
  });
  // 预览已生效……
  await expect(rows.locator('.product-name-link')).toHaveText(['香港标准', '香港旗舰', '香港至尊', '香港轻量']);

  // ……但分页区在 .product-table-card 内、.table-scroll 外：不算落在表格宿主里，应还原而不是提交。
  const paginationBox = await page.locator('.pagination-row').boundingBox();
  if (!paginationBox) throw new Error('分页区不可见');
  await page.mouse.move(paginationBox.x + paginationBox.width / 2, paginationBox.y + paginationBox.height / 2);
  await page.mouse.move(paginationBox.x + paginationBox.width / 2 + 4, paginationBox.y + paginationBox.height / 2 + 2);
  await page.waitForTimeout(80);
  await page.mouse.up();

  await expect.poll(() => rows.locator('.product-name-link').allTextContents()).toEqual(initial);
  expect(sortRequests(state, '/products/sort-order')).toHaveLength(0);
});
