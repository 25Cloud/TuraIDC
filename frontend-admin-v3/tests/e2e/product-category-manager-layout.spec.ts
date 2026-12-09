import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 一级分组管理对话框的列表可视回归。
 *
 * 客户反馈「编辑一级分组时，分组列表显示不完整」：列表底部被对话框裁掉，
 * 且因为外层是 overflow:hidden 而不是列表自身滚动，滚也滚不到。
 *
 * 根因：`.type-manager` 没有高度约束，列表的 max-height 是相对视口的
 * min(44vh, 390px)，编辑区 + 列表合计高度超过对话框 body 的可视高度。
 *
 * 本文件锁住三条，避免以后调整编辑区排版时再压掉列表：
 *  1. 列表容器自己能滚（scrollHeight > clientHeight），而不是被外层裁切；
 *  2. 列表在常见桌面视口下至少能完整显示 2 行分组；
 *  3. 编辑区的表单字段（含 URL 标识）不被压成半截。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-typemanager', nickname: '分组回归', permissions: ['*'] },
  features: {},
};

/** 造 9 个一级分组：超过一屏，强制出现滚动 */
const PRODUCT_TYPES = Array.from({ length: 9 }, (_, index) => ({
  value: `type-${index}`,
  label: index === 1 ? '游戏云物理机（高防大带宽专用线路）' : `分组${index + 1}`,
  product_type: 'vps',
  slug: `slug-${index}`,
  icon: 'Platform',
  is_hidden: 0,
  usage_count: index,
  group_count: index + 1,
}));

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'typemanager-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.includes('product-types')) {
      return ok({ list: PRODUCT_TYPES, total: PRODUCT_TYPES.length, page: 1, page_size: 50 });
    }

    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

/** 打开「管理一级分组」并进入编辑态（编辑态才会渲染 URL 标识等全部字段） */
async function openTypeManagerInEditMode(page: Page) {
  await page.goto('/admin/products');
  await page.locator('.type-manage-button').first().click();
  await expect(page.locator('.type-manager')).toBeVisible({ timeout: 20_000 });

  const firstItem = page.locator('.type-manager-item').first();
  await expect(firstItem).toBeVisible();
  // 操作区第 3 个按钮是「编辑」
  await firstItem.locator('.type-manager-actions button').nth(2).click();
  await expect(page.locator('.type-manager-editor.is-editing')).toBeVisible();
}

test.describe('一级分组管理：列表可视', () => {
  test('列表自身可滚动，不被对话框裁切', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openTypeManagerInEditMode(page);

    const metrics = await page.evaluate(() => {
      const items = document.querySelector('.type-manager-items');
      const body = document.querySelector('.type-manager-dialog .t-dialog__body');
      if (!items || !body) return null;

      const itemsRect = items.getBoundingClientRect();
      const bodyRect = body.getBoundingClientRect();

      return {
        itemsScrollHeight: items.scrollHeight,
        itemsClientHeight: items.clientHeight,
        itemsBottom: Math.round(itemsRect.bottom),
        bodyBottom: Math.round(bodyRect.bottom),
      };
    });

    expect(metrics).not.toBeNull();
    // 内容比可视区高 → 必须有滚动，而不是被裁掉
    expect(metrics!.itemsScrollHeight).toBeGreaterThan(metrics!.itemsClientHeight);
    // 列表底边不能越过对话框 body 的底边（越过就是被裁）
    expect(metrics!.itemsBottom).toBeLessThanOrEqual(metrics!.bodyBottom + 1);
  });

  test('桌面视口下至少完整显示 2 行分组', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openTypeManagerInEditMode(page);

    const visibleRows = await page.evaluate(() => {
      const items = document.querySelector('.type-manager-items');
      const firstItem = document.querySelector('.type-manager-item') as HTMLElement | null;
      if (!items || !firstItem) return 0;

      const rowHeight = firstItem.getBoundingClientRect().height;
      const gap = 6;
      if (rowHeight <= 0) return 0;

      return Math.floor(items.clientHeight / (rowHeight + gap));
    });

    expect(visibleRows).toBeGreaterThanOrEqual(2);
  });

  test('编辑态下 URL 标识字段可见且不被压成竖条', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await openTypeManagerInEditMode(page);

    const slugField = page.locator('.type-slug-form-item');
    await expect(slugField).toBeVisible();

    const box = await slugField.boundingBox();
    expect(box).not.toBeNull();
    // 跨满整行时宽度应显著大于窄列（原来约 220px 会挤成 5 行竖条）
    expect(box!.width).toBeGreaterThan(320);
  });
});
