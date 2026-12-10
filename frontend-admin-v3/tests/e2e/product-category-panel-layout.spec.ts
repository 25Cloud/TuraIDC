import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

interface MockChild {
  id: number;
  name: string;
  level: number;
  effective_product_group_level: number;
  product_type: string;
  product_type_label: string;
  status: number;
  products_count: number;
  children: MockChild[];
}

/**
 * 商品分类面板在限高断点下的可视回归。
 *
 * 平板（≤1024px）与横屏手机（高≤500px）会给 `.category-panel` 加
 * `max-height` + `overflow: hidden`。如果高度链没传到内部的分类树，
 * 树会按自身 max-height 撑开、超出卡片的部分被直接裁掉且滚不到，
 * 表现为「分类列表显示不完整」——与一级分组弹窗是同一类缺陷。
 *
 * TDesign 的 t-card 在 body 外还套一层 `.t-loading__parent`，
 * 它默认 display:block，会把 flex 列截断，所以这条链要一起校验。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-categorypanel', nickname: '分类面板回归', permissions: ['*'] },
  features: {},
};

/** 一棵必然超过 520px 的分类树（3 个一级 + 每个 6 个二级 = 21 行） */
function buildCategoryTree() {
  return Array.from({ length: 3 }, (_, first) => ({
    id: first + 1,
    name: `一级分类${first + 1}`,
    level: 1,
    effective_product_group_level: 1,
    product_type: 'vps',
    product_type_label: '云服务器',
    status: 1,
    products_count: 10,
    children: Array.from({ length: 6 }, (_, second): MockChild => ({
      id: 100 + first * 10 + second,
      name: `二级分类${first + 1}-${second + 1}`,
      level: 2,
      effective_product_group_level: 2,
      product_type: 'vps',
      product_type_label: '云服务器',
      status: 1,
      products_count: second,
      children: [],
    })),
  }));
}

async function seedCategoryPage(page: Page, width: number, height: number) {
  await page.setViewportSize({ width, height });
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'categorypanel-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);
    if (pathname.includes('/product-groups')) {
      const tree = buildCategoryTree();
      return ok({ tree, list: tree, total: tree.length, page: 1, page_size: 50 });
    }
    if (pathname.includes('product-types')) return ok({ list: [], total: 0, page: 1, page_size: 50 });
    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });

  await page.goto('/admin/products');
  await expect(page.locator('.catalog-layout > .category-panel')).toBeVisible({ timeout: 20_000 });
  await expect(page.locator('.catalog-layout > .category-panel .category-tree-row').first()).toBeVisible();
}

/** 读出限高卡片与其内部分类树的可视/内容高度 */
async function readPanelMetrics(page: Page) {
  return page.evaluate(() => {
    const panel = document.querySelector('.catalog-layout > .category-panel') as HTMLElement | null;
    const tree = document.querySelector('.catalog-layout > .category-panel .category-tree') as HTMLElement | null;
    const loadingParent = panel?.querySelector('.t-loading__parent') as HTMLElement | null;
    if (!panel || !tree) return null;

    const panelRect = panel.getBoundingClientRect();
    const treeRect = tree.getBoundingClientRect();

    return {
      panelClientHeight: panel.clientHeight,
      panelScrollHeight: panel.scrollHeight,
      panelOverflowY: getComputedStyle(panel).overflowY,
      loadingParentDisplay: loadingParent ? getComputedStyle(loadingParent).display : 'missing',
      treeClientHeight: tree.clientHeight,
      treeScrollHeight: tree.scrollHeight,
      treeBottom: Math.round(treeRect.bottom),
      panelBottom: Math.round(panelRect.bottom),
      treeOverflowY: getComputedStyle(tree).overflowY,
    };
  });
}

/** 卡片自身不能溢出（溢出就说明内部高度没被约束，内容会被裁） */
function expectPanelNotOverflowing(metrics: NonNullable<Awaited<ReturnType<typeof readPanelMetrics>>>) {
  expect(metrics.panelScrollHeight).toBeLessThanOrEqual(metrics.panelClientHeight + 1);
  expect(metrics.treeOverflowY).toMatch(/auto|scroll/);
  expect(metrics.treeBottom).toBeLessThanOrEqual(metrics.panelBottom + 1);
}

test.describe('商品分类面板：限高断点下不裁切', () => {
  // 用例自己 setViewportSize 指定断点，跑一遍即可；projects 里已有 tablet/mobile
  // 设备预设，重复跑同一组视口只会放大 webkit 与 chrome channel 的不兼容噪声。
  test.skip(({ browserName }) => browserName !== 'chromium', '本文件锁的是断点计算，只跑 chromium');

  test('平板视口下卡片不溢出、分类树自身滚动', async ({ page }) => {
    await seedCategoryPage(page, 820, 1000);

    const metrics = await readPanelMetrics(page);
    expect(metrics).not.toBeNull();

    // t-card 的 loading 包装层必须参与 flex，否则高度链在这里断掉
    expect(metrics!.loadingParentDisplay).toBe('flex');
    expectPanelNotOverflowing(metrics!);
    // 树内容超出一屏，必须能滚
    expect(metrics!.treeScrollHeight).toBeGreaterThan(metrics!.treeClientHeight);
  });

  test('横屏手机视口下卡片不溢出、分类树自身滚动', async ({ page }) => {
    await seedCategoryPage(page, 740, 360);

    const metrics = await readPanelMetrics(page);
    expect(metrics).not.toBeNull();

    expect(metrics!.loadingParentDisplay).toBe('flex');
    expectPanelNotOverflowing(metrics!);
    expect(metrics!.treeScrollHeight).toBeGreaterThan(metrics!.treeClientHeight);
  });

  test('桌面视口下分类树保持自身滚动上限', async ({ page }) => {
    await seedCategoryPage(page, 1440, 900);

    const metrics = await readPanelMetrics(page);
    expect(metrics).not.toBeNull();

    // 桌面没有限高卡片，树的 max-height 仍生效（不会被 flex 改写成无限高）
    expect(metrics!.treeOverflowY).toMatch(/auto|scroll/);
    expect(metrics!.treeScrollHeight).toBeGreaterThan(metrics!.treeClientHeight);
  });
});
