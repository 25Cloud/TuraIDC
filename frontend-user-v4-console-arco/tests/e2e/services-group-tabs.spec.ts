import { expect, test } from '@playwright/test';

/**
 * 控制台「服务实例」按一级分组切分。
 *
 * 背景：实例列表此前只有一个不起眼的「服务分类」下拉，一级分组（云服务器 / 游戏云 /
 * 虚拟主机……）混在一起看不出自己有哪些产品。现在桌面端顶部是一条一级分组 tab，
 * 第一项是「全部产品」，每项带该分组的实例数；窄屏仍用同源的下拉（改的是同一个
 * filters.catalog_type）。切换后地址要带上 catalog_type，刷新与分享停在同一分组。
 */
import { listRequests, mockServicesApi, SERVICES } from './helpers/serviceList';

test('用户服务列表仅将明确删除的状态码 4 显示为已删除', async ({ page }) => {
  await mockServicesApi(page);
  const list = [
    { ...SERVICES.vps[0], status: 4, status_label: '已删除', upstream: { status: 'deleted' } },
    { ...SERVICES.vps[1], status: 4, status_label: '已取消', upstream: { status: 'deleted' } },
  ];
  await page.route(/\/api\/v2\/client\/services(?:\?|$)/, (route) =>
    route.fulfill({ json: { code: 0, data: { list, total: list.length, page: 1, page_size: 10 } } }),
  );
  await page.goto('/client/services');
  const cards = page.locator('.service-row-card');
  await expect(cards.filter({ hasText: '香港云服务器 2C4G' })).toContainText('已删除');
  await expect(cards.filter({ hasText: '上海云服务器 4C8G' })).toContainText('已取消');
});

test.describe('服务实例按一级分组切分', () => {
  test('桌面端一级分组 tab 带实例数，切换后地址与列表同步', async ({ page }) => {
    await mockServicesApi(page);
    await page.goto('/client/services');

    const tabs = page.locator('.service-group-tabs');
    await expect(tabs).toBeVisible();

    // 第一个是「全部产品」，后面按一级分组排，每项带数量
    const tabItems = tabs.locator('.service-group-tab');
    await expect(tabItems).toHaveCount(3);
    await expect(tabItems.nth(0)).toContainText('全部商品');
    await expect(tabItems.nth(0)).toContainText('3');
    await expect(tabItems.nth(1)).toContainText('云服务器');
    await expect(tabItems.nth(1)).toContainText('2');
    await expect(tabItems.nth(2)).toContainText('游戏云');
    await expect(tabItems.nth(2)).toContainText('1');
    await expect(tabItems.nth(0)).toHaveClass(/is-active/);

    // 切到「云服务器」：地址带上 catalog_type，请求带上，列表只剩这一组
    await tabItems.nth(1).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('catalog_type')).toBe('vps');
    await expect.poll(() => listRequests[listRequests.length - 1].get('catalog_type')).toBe('vps');
    await expect(page.locator('.service-row-card')).toHaveCount(2);
    await expect(page.locator('.service-row-card').filter({ hasText: '香港云服务器 2C4G' })).toHaveCount(1);
    await expect(page.locator('.service-row-card').filter({ hasText: 'NAT 游戏云 EGS' })).toHaveCount(0);
    await expect(tabItems.nth(1)).toHaveClass(/is-active/);

    // 切到「游戏云」
    await tabItems.nth(2).click();
    await expect.poll(() => new URL(page.url()).searchParams.get('catalog_type')).toBe('dedicated');
    await expect(page.locator('.service-row-card')).toHaveCount(1);

    // 回到「全部产品」：地址清掉 catalog_type，列表恢复全部
    await tabItems.nth(0).click();
    await expect.poll(() => new URL(page.url()).searchParams.has('catalog_type')).toBe(false);
    await expect(page.locator('.service-row-card')).toHaveCount(3);
  });

  test('带 catalog_type 进入时选中对应 tab', async ({ page }) => {
    await mockServicesApi(page);
    await page.goto('/client/services?catalog_type=dedicated');

    const tabItems = page.locator('.service-group-tabs .service-group-tab');
    await expect(tabItems.nth(2)).toHaveClass(/is-active/);
    await expect(page.locator('.service-row-card')).toHaveCount(1);
  });

  test('窄屏用下拉而不是 tab，两者同源', async ({ page }) => {
    await page.setViewportSize({ width: 480, height: 900 });
    await mockServicesApi(page);
    await page.goto('/client/services');

    await expect(page.locator('.service-group-tabs')).toBeHidden();
    await expect(page.locator('.service-filter-bar__catalog')).toBeVisible();
  });
});
