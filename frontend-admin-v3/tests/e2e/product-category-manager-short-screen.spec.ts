import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 一级分组管理对话框：短屏（横屏手机）下的可用性回归。
 *
 * 与 #103 / #104 是同一族缺陷：对话框 body 限高 + overflow:hidden，各区块
 * 又都用视口相对高度（编辑区 46vh、列表 46vh），在矮视口里固定区就吃光预算，
 * 列表被压到十几像素、一行都看不到，底部按钮还会被列表/编辑区轮番遮挡。
 *
 * 实测（修复前，844x390）：列表高 16px、visibleRows=0，编辑按钮点不动。
 * 修复策略：短屏（高 <= 500px）放弃分区滚动，改由 .type-manager 整体滚动，
 * 列表保留自身 132px 滚动窗口，条目按内容自然撑开。
 *
 * 本文件锁四条：
 *  1. 任何视口下列表内容都可达（列表自身滚，或外层 .type-manager 滚）；
 *  2. 条目内容不溢出自身盒子（曾因 min-height 写死被压成 40px/溢出 176px）；
 *  3. 横向不裁切；
 *  4. 短屏下编辑按钮真实可点（不被其他区块遮挡）。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-typemanager-short', nickname: '短屏回归', permissions: ['*'] },
  features: {},
};

/** 9 个一级分组：必然超出任何视口的列表可视高度 */
const PRODUCT_TYPES = Array.from({ length: 9 }, (_, index) => ({
  value: `type-${index}`,
  label: `分组${index + 1}`,
  product_type: 'vps',
  slug: `slug-${index}`,
  icon: 'Platform',
  is_hidden: 0,
  usage_count: index,
  group_count: index + 1,
}));

async function seedTypeManagerPage(page: Page, width: number, height: number) {
  await page.setViewportSize({ width, height });
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'typemanager-short-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);
    if (pathname.includes('product-types')) {
      return ok({ list: PRODUCT_TYPES, total: PRODUCT_TYPES.length, page: 1, page_size: 50 });
    }
    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });

  await page.goto('/admin/products');
  await expect(page.locator('.type-manage-button').first()).toBeAttached({ timeout: 20_000 });
  // 窄屏下入口在移动目录抽屉里，用程序点击打开对话框（与用户点同一条路径）
  await page
    .locator('.type-manage-button')
    .first()
    .evaluate((el: HTMLElement) => el.click());
  await expect(page.locator('.type-manager')).toBeVisible({ timeout: 20_000 });
  await expect(page.locator('.type-manager-item').first()).toBeVisible();
}

/** 读出列表可达性 / 条目溢出 / 横向裁切 */
async function readListMetrics(page: Page) {
  return page.evaluate(() => {
    const manager = document.querySelector('.type-manager') as HTMLElement | null;
    const items = document.querySelector('.type-manager-items') as HTMLElement | null;
    const item = document.querySelector('.type-manager-item') as HTMLElement | null;
    if (!manager || !items || !item) return null;

    const itemsOverflowY = getComputedStyle(items).overflowY;
    return {
      itemsOverflowY,
      itemsScrollHeight: items.scrollHeight,
      itemsClientHeight: items.clientHeight,
      managerScrollHeight: manager.scrollHeight,
      managerClientHeight: manager.clientHeight,
      itemScrollHeight: item.scrollHeight,
      itemClientHeight: item.clientHeight,
      itemScrollWidth: item.scrollWidth,
      itemClientWidth: item.clientWidth,
    };
  });
}

const VIEWPORTS = [
  { label: '桌面 1440x900', width: 1440, height: 900 },
  { label: '笔记本 1366x768', width: 1366, height: 768 },
  { label: '手机竖 390x844', width: 390, height: 844 },
  { label: '横屏手机 844x390', width: 844, height: 390 },
  { label: '横屏手机（矮）740x360', width: 740, height: 360 },
];

test.describe('一级分组管理：短屏可用性', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', '锁的是断点计算，只跑 chromium');

  for (const vp of VIEWPORTS) {
    test(`${vp.label} 下分组列表可达且条目不溢出`, async ({ page }) => {
      await seedTypeManagerPage(page, vp.width, vp.height);

      const metrics = await readListMetrics(page);
      expect(metrics).not.toBeNull();

      // 1. 列表内容必须可达：列表自身滚，或外层 .type-manager 滚
      const listScrolls = /auto|scroll/.test(metrics!.itemsOverflowY);
      const listHasOverflow = metrics!.itemsScrollHeight > metrics!.itemsClientHeight + 1;
      const managerScrolls = metrics!.managerScrollHeight > metrics!.managerClientHeight + 1;
      expect(listScrolls || managerScrolls).toBe(true);
      if (listScrolls) expect(listHasOverflow).toBe(true);

      // 2. 条目按内容撑开，不溢出自身盒子
      expect(metrics!.itemScrollHeight).toBeLessThanOrEqual(metrics!.itemClientHeight + 2);

      // 3. 横向不裁切
      expect(metrics!.itemScrollWidth).toBeLessThanOrEqual(metrics!.itemClientWidth + 2);
    });
  }

  test('横屏短屏下编辑按钮可真实点击（不被其他区块遮挡）', async ({ page }) => {
    await seedTypeManagerPage(page, 844, 390);

    const firstItem = page.locator('.type-manager-item').first();
    const editButton = firstItem.locator('.type-manager-actions button').nth(2);

    await editButton.scrollIntoViewIfNeeded();
    // 真实点击：若被列表/编辑区/底部条遮挡会超时失败
    await editButton.click({ timeout: 10_000 });

    await expect(page.locator('.type-manager-editor.is-editing')).toBeVisible();
  });
});
