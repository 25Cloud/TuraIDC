import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import type { ProductGroupV2Record } from '../../src/api/product';

const secondGroupName = '云服务器';

/**
 * 商品目录「同步上游」：二级分组 / 三级分组 / 商品三个菜单入口共用一个弹窗。
 *
 * 弹窗复选默认全选（描述 / 价格 / 配置）；「同步价格」提交时映射为后端的
 * sync_pricing + sync_config_pricing 两个开关。断言锁定三件事：
 *   1. 三个入口的 scope_type 映射正确（product / second_group）；
 *   2. 默认全选 → payload 四个开关全 true；
 *   3. 取消「同步描述」→ payload 只关 sync_description，其余保持 true。
 */

async function ensureProductListView(page: Page) {
  if ((page.viewportSize()?.width ?? 1440) <= 768) {
    await page.getByRole('button', { name: '列表式' }).click();
  }
}

function groupTree(): ProductGroupV2Record[] {
  return [
    {
      id: 50,
      name: '产品分组',
      level: 1,
      product_type: 'cloud_server',
      first_product_group_id: 50,
      first_product_group_code: 'vps',
      effective_product_group_id: 50,
      effective_product_group_level: 1,
      status: 1,
      children: [
        {
          id: 52,
          name: secondGroupName,
          parent_id: 50,
          level: 2,
          product_type: 'cloud_server',
          first_product_group_id: 50,
          first_product_group_code: 'vps',
          second_product_group_id: 52,
          effective_product_group_id: 52,
          effective_product_group_level: 2,
          status: 1,
          children: [],
        } as ProductGroupV2Record,
      ],
    } as ProductGroupV2Record,
  ];
}

function productSummary(): Record<string, unknown> {
  return {
    id: 101,
    name: '标准云服务器',
    display_name: '标准云服务器',
    product_display_name: '标准云服务器',
    product_spec_display: '2C4G',
    product_type: 'cloud_server',
    product_type_label: '云服务器',
    type: 'cloud_server',
    effective_product_group_full_name: '计算 / 通用型',
    monthly_price: '88.00',
    primary_cycle: 'monthly',
    primary_price: { cycle: 'monthly', amount: '88.00' },
    lifecycle_status: 'active',
    status: 1,
    stock: 10,
    config_options: [],
  };
}

async function clickGroupMenuItem(page: Page, groupName: string, item: string | RegExp) {
  const tree = page.locator('.catalog-layout > .category-panel .category-tree');
  await tree.locator('.category-tree-row').filter({ hasText: groupName }).locator('.category-menu-trigger').click();
  await page.locator('.t-popup:visible .t-dropdown__item').filter({ hasText: item }).click();
}

function mockCatalogSyncResponse(): Record<string, unknown> {
  return {
    scope_type: 'product',
    scope_id: 101,
    product_count: 1,
    product_ids: [101],
    pricing_config: {
      requested_count: 1,
      synced_count: 1,
      skipped_count: 0,
      sync_pricing: true,
      sync_config_options: true,
      sync_config_pricing: true,
      items: [
        {
          status: 'synced',
          product_id: 101,
          product_name: '标准云服务器',
          supplier_id: 3,
          supplier_name: 'MD供应商',
          updated_fields: [],
        },
      ],
    },
    description: {
      items: [],
      summary: { total: 1, synced: 1, changed: 0, skipped: 0, failed: 0 },
    },
  };
}

test.describe('商品目录同步上游', () => {
  test.beforeEach(async ({ page }) => {
    await page.addInitScript(() => {
      window.localStorage.setItem('admin_token', 'catalog-sync-test-token');
      window.localStorage.setItem('admin_last_active_at', String(Date.now()));
    });

    await page.route('**/api/v2/site/config**', async (route) => {
      await route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
      });
    });

    await page.route('**/api/v2/admin/**', async (route) => {
      const url = new URL(route.request().url());
      const respond = (data: unknown) =>
        route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (url.pathname.endsWith('/auth/info')) {
        return respond({ admin: { id: 1, username: 'catalog-sync', nickname: 'catalog-sync', permissions: ['*'] } });
      }
      if (url.pathname.endsWith('/product-types')) {
        return respond({
          list: [{ value: 'vps', label: '云服务器', usage_count: 1, product_type: 'cloud_server' }],
        });
      }
      if (url.pathname.endsWith('/product-groups/tree')) {
        return respond({ tree: groupTree(), total: 1 });
      }
      if (url.pathname.endsWith('/products')) {
        return respond({ list: [productSummary()], total: 1, page: 1, page_size: 20 });
      }
      if (url.pathname.endsWith('/products/catalog-sync')) {
        return respond(mockCatalogSyncResponse());
      }
      return respond({});
    });
  });

  test('弹窗默认四个同步项全选，商品入口提交 scope_type=product', async ({ page }) => {
    const syncRequest = page.waitForRequest(
      (request) =>
        request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/v2/admin/products/catalog-sync'),
    );

    await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
    await ensureProductListView(page);

    const row = page.locator('tr').filter({ hasText: '标准云服务器' }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: /更多/ }).first().click();
    await page
      .locator('.t-popup:visible .t-dropdown__item')
      .filter({ hasText: /^同步上游$/ })
      .click();

    const dialog = page.locator('.t-dialog:visible');
    await expect(dialog).toContainText('同步上游');
    await expect(dialog).toContainText('标准云服务器');

    // 默认全选：四个复选框都处于选中态
    for (const label of ['同步描述', '同步价格', '同步配置', '同步试用']) {
      await expect(dialog.locator('.t-checkbox').filter({ hasText: label })).toHaveClass(/t-is-checked/);
    }

    await dialog.getByRole('button', { name: '开始同步' }).click();

    const request = await syncRequest;
    expect(request.postDataJSON()).toMatchObject({
      scope_type: 'product',
      scope_id: 101,
      sync_description: true,
      sync_pricing: true,
      sync_config_options: true,
      sync_config_pricing: true,
      sync_trial: true,
    });

    // 成功提示带数量（mock 返回 1 成功 0 跳过）
    await expect(page.locator('.t-message')).toContainText('价格与配置同步完成');
  });

  test('二级分组入口提交 scope_type=second_group，取消描述只关 sync_description', async ({ page }) => {
    test.skip(test.info().project.name !== 'desktop', '分组菜单入口在窄屏渲染为卡片/抽屉形态，桌面端菜单结构更稳定');
    const syncRequest = page.waitForRequest(
      (request) =>
        request.method() === 'POST' && new URL(request.url()).pathname.endsWith('/v2/admin/products/catalog-sync'),
    );

    await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
    await clickGroupMenuItem(page, secondGroupName, /^同步上游$/);

    const dialog = page.locator('.t-dialog:visible');
    await expect(dialog).toContainText('云服务器');

    // 取消「同步描述」，其余保持勾选
    await dialog.locator('.t-checkbox').filter({ hasText: '同步描述' }).click();
    await expect(dialog.locator('.t-checkbox').filter({ hasText: '同步描述' })).not.toHaveClass(/t-is-checked/);
    await expect(dialog.locator('.t-checkbox').filter({ hasText: '同步价格' })).toHaveClass(/t-is-checked/);
    await expect(dialog.locator('.t-checkbox').filter({ hasText: '同步配置' })).toHaveClass(/t-is-checked/);

    await dialog.getByRole('button', { name: '开始同步' }).click();

    const request = await syncRequest;
    expect(request.postDataJSON()).toMatchObject({
      scope_type: 'second_group',
      scope_id: 52,
      sync_description: false,
      sync_pricing: true,
      sync_config_options: true,
      sync_config_pricing: true,
    });
  });

  test('全部取消时拦截提交且不发起请求', async ({ page }) => {
    let syncCalled = false;
    page.on('request', (request) => {
      if (request.url().includes('/products/catalog-sync')) syncCalled = true;
    });

    await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });
    await ensureProductListView(page);

    const row = page.locator('tr').filter({ hasText: '标准云服务器' }).first();
    await expect(row).toBeVisible();
    await row.getByRole('button', { name: /更多/ }).first().click();
    await page
      .locator('.t-popup:visible .t-dropdown__item')
      .filter({ hasText: /^同步上游$/ })
      .click();

    const dialog = page.locator('.t-dialog:visible');
    for (const label of ['同步描述', '同步价格', '同步配置', '同步试用']) {
      await dialog.locator('.t-checkbox').filter({ hasText: label }).click();
    }
    await dialog.getByRole('button', { name: '开始同步' }).click();

    // 前端拦截：不发起请求
    await page.waitForTimeout(600);
    expect(syncCalled).toBe(false);
  });
});
