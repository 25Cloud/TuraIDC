import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 本轮补齐「列表 / 卡片」切换的页面回归。
 *
 * 后台此前风格分裂：一部分列表页只能看表格、没有切换入口。这批把它们
 * 与既有页面（工单 / 订单 / 实例 / 用户）拉齐。本文件锁两件事：
 *  1. 桌面能看到切换入口；
 *  2. 切到卡片后确实换成卡片（主列表表格消失、卡片出现），且能切回列表。
 *
 * 定位说明：
 *  - 切换按钮用组件自己的类 `.admin-view-mode-btn` 精确点，不按位置猜
 *    （工具栏里还有「新增」等按钮，`.last()` 会点错）。
 *  - 主列表表格的锚点各页并不统一：有的包了 `.table-scroll`、有的直接是
 *    `<t-table>`；还有的页面除主列表外另有多余表格（如内容页的分类侧栏），
 *    那些不受切换控制。因此每个用例显式传入本页主列表的选择器。
 */

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'view-mode-extra-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) {
      return reply({
        admin: { id: 1, username: 'view-mode-extra', nickname: 'view-mode-extra', permissions: ['*'] },
        features: {},
      });
    }

    if (pathname.includes('statistics') || pathname.includes('summary') || pathname.includes('options')) {
      return reply([]);
    }

    return reply({
      list: [
        {
          id: 1,
          name: '示例记录',
          title: '示例记录',
          nickname: '示例',
          username: 'demo',
          email: 'demo@example.com',
          code: 'DEMO',
          status: 1,
          level: '1',
          created_at: '2026-12-01 00:00:00',
          updated_at: '2026-12-01 00:00:00',
          description: '描述',
        },
      ],
      total: 1,
      page: 1,
      page_size: 20,
    });
  });
}

/** 切换组件的两个按钮：list 在左、card 在右 */
function modeButtons(page: Page) {
  return page.locator('.admin-list-toolbar .admin-view-mode-btn');
}

/**
 * 断言：桌面有切换入口；切卡片后主列表消失、卡片出现；再切回列表可逆。
 *
 * @param page Playwright 页面对象
 * @param listSelector 本页主列表容器的选择器（必须受视图切换控制）
 * @param cardSelector 本页卡片容器类名
 */
async function expectCardSwitchWorks(page: Page, listSelector: string, cardSelector: string) {
  const buttons = modeButtons(page);
  const list = page.locator(listSelector);
  const card = page.locator(cardSelector).first();

  // 1. 桌面必须有切换入口（本批的目标就是补上它）
  await expect(buttons).toHaveCount(2, { timeout: 20_000 });

  // 列表视图：主列表在场、卡片不在
  await expect(list.first()).toBeVisible({ timeout: 20_000 });
  await expect(card).toHaveCount(0);

  // 2. 点「卡片」按钮（第 2 个）
  await buttons.nth(1).click();
  await expect(list).toHaveCount(0, { timeout: 15_000 });
  await expect(card).toBeVisible({ timeout: 15_000 });

  // 3. 点「列表」按钮，确认可逆
  await buttons.nth(0).click();
  await expect(list.first()).toBeVisible({ timeout: 15_000 });
  await expect(card).toHaveCount(0);
}

test.describe('补齐切换入口的列表页', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', '断点与交互断言，只跑 chromium');

  test('管理员列表', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/system/staff', { waitUntil: 'domcontentloaded' });
    // 该页表格没有 .table-scroll 包裹，直接以 t-table 为主列表锚点（页面内只有一个）
    await expectCardSwitchWorks(page, '.t-table', '.staff-mobile-list');
  });

  test('角色列表', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/system/roles', { waitUntil: 'domcontentloaded' });
    await expectCardSwitchWorks(page, '.t-table', '.roles-mobile-list');
  });

  test('会员等级', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/member-levels', { waitUntil: 'domcontentloaded' });
    await expectCardSwitchWorks(page, '.table-scroll', '.mobile-list');
  });

  test('内容中心', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    // 内容页有两个路由（公告 / 帮助中心）共用同一组件，任取其一即可验证列表形态
    await page.goto('/admin/content/notices', { waitUntil: 'domcontentloaded' });
    // 该页除主列表外还有分类管理表格，用 .table-scroll 只锁主列表
    await expectCardSwitchWorks(page, '.table-scroll', '.mobile-list');
  });

  test('活动券管理', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/coupon-campaigns', { waitUntil: 'domcontentloaded' });
    await expectCardSwitchWorks(page, '.table-scroll', '.campaign-mobile-list');
  });

  test('代理折扣（代理组 tab）', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/agent-discounts', { waitUntil: 'domcontentloaded' });
    await expectCardSwitchWorks(page, '.table-scroll', '.agent-group-card-list');
  });

  test('代理折扣：窄屏直接用卡片，不出现横滑提示', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/agent-discounts', { waitUntil: 'domcontentloaded' });

    // 窄屏一律卡片：与全站其它列表页一致
    await expect(page.locator('.agent-group-card-list').first()).toBeVisible({ timeout: 20_000 });
    await expect(page.locator('.table-scroll')).toHaveCount(0);
    // 横滑提示不该出现（表格根本没渲染）
    await expect(page.locator('.table-scroll-hint').first()).toBeHidden();
  });
});
