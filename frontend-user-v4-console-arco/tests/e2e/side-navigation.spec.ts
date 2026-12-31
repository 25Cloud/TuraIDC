import type { Locator } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, USER_INFO } from './helpers/serviceList';

const sectionItems = {
  首页: ['控制台'],
  商品与服务: ['我的实例', '购买商品'],
  交易记录: ['订单记录', '账单记录'],
  钱包与充值: ['账户充值', '充值记录'],
  优惠与活动: ['优惠券中心', '推荐奖励'],
  帮助与支持: ['工单支持', '系统公告', '帮助中心'],
  账户设置: ['个人资料', '账户安全', '消息提醒', '实名认证', 'API 凭据'],
};
const sectionNames = Object.keys(sectionItems);

async function expectStyles(locator: Locator, styles: Record<string, string>) {
  for (const [property, value] of Object.entries(styles)) {
    await expect(locator).toHaveCSS(property, value);
  }
}

test.beforeEach(async ({ page }) => {
  await mockServicesApi(page);
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ json: { code: 0, data: { site_name: '风尚云', brand_primary_color: '#165dff' } } }),
  );
});

test('展开业务侧栏保留全部分组和权限，支持收起及紧凑弹层', async ({ page }, testInfo) => {
  await page.addInitScript(() => {
    // 旧的折叠偏好不能让新侧栏漏掉分组。
    localStorage.setItem('setting', JSON.stringify({ menuAutoCollapsed: true }));
  });
  await page.setViewportSize({ width: 1440, height: 680 });
  await page.goto('/client/services');

  const sidebar = page.locator('.side-nav-shell');
  const title = sidebar.locator('.side-nav-title');
  const toggle = sidebar.locator('.side-nav-toggle');
  const titles = sidebar.locator('.arco-menu-group-title');
  const selected = sidebar.locator('.arco-menu-item.arco-menu-selected');
  const trades = sidebar.getByRole('group', { name: '交易记录', exact: true });

  await expect(sidebar).toHaveCSS('width', '200px');
  await expect(title).toBeVisible();
  await expect(title).toHaveText('用户中心');
  await expect(title).toHaveJSProperty('offsetHeight', 51);
  await expectStyles(title, { 'font-size': '16px', 'line-height': '24px', 'font-weight': '600' });
  await expect(titles).toHaveText(sectionNames);
  await expect(sidebar.locator('.arco-menu-inline-header')).toHaveCount(0);
  for (const [name, items] of Object.entries(sectionItems)) {
    await expect(sidebar.getByRole('group', { name, exact: true }).locator('.arco-menu-item')).toHaveText(items);
  }
  await expect(sidebar.getByText('退款中心', { exact: true })).toHaveCount(0);
  await expectStyles(titles.first(), {
    'font-size': '12px',
    'line-height': '20px',
    'font-weight': '600',
    color: 'rgba(0, 0, 0, 0.5)',
    cursor: 'default',
  });
  await expect(selected).toHaveText('我的实例');
  await expectStyles(selected, {
    'font-size': '14px',
    'line-height': '20px',
    'font-weight': '400',
    color: 'rgba(0, 0, 0, 0.9)',
    'background-color': 'rgb(229, 236, 255)',
  });
  await expect.poll(() => selected.boundingBox()).toMatchObject({ x: 8, width: 184, height: 36 });
  const icon = selected.locator('.arco-menu-icon .arco-icon');
  await expect(icon).toBeVisible();
  await expect.poll(() => icon.boundingBox()).toMatchObject({ x: 18, width: 16, height: 16 });
  await expect.poll(() => selected.locator('.arco-menu-title').boundingBox()).toMatchObject({ x: 44 });
  await expect(icon).toHaveCSS('mask-image', /sidebar-server|data:image\/svg/);
  await expect(sidebar.locator('.arco-menu-inner').first()).toHaveCSS('padding-inline-start', '8px');
  await expect(toggle).toBeInViewport({ ratio: 1 });
  await expect(toggle).toHaveText('收起', { useInnerText: true });
  await expect(toggle).toHaveAttribute('aria-label', '收起侧栏');
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
  await expect.poll(() => toggle.boundingBox()).toMatchObject({ x: 8, width: 183, height: 37 });
  await page.screenshot({ path: testInfo.outputPath('常驻业务侧栏.png') });

  const bill = trades.locator('.arco-menu-item').filter({ hasText: '账单记录' });
  await bill.hover();
  await expect(bill).toHaveCSS('background-color', 'rgb(247, 248, 251)');
  await selected.hover();
  await expect(bill).toHaveCSS('background-color', 'rgba(0, 0, 0, 0)');
  await expect(selected).toHaveCSS('background-color', 'rgb(229, 236, 255)');
  await trades.getByText('账单记录', { exact: true }).click();
  await expect(page).toHaveURL(/\/client\/invoices$/);
  await expect(selected).toHaveText('账单记录');
  await expect(titles).toHaveText(sectionNames);

  await sidebar.getByRole('button', { name: '收起侧栏', exact: true }).click();
  await expect(sidebar).toHaveCSS('width', '64px');
  await expect(title).toBeHidden();
  await expect(titles).toHaveCount(0);
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await expect(toggle).toHaveText('', { useInnerText: true });
  const tradePopup = sidebar.locator('.arco-menu-pop-header').filter({ hasText: '交易记录' });
  await expect(tradePopup.locator('.arco-menu-icon')).toBeVisible();
  await tradePopup.hover();
  const popup = page.locator('.arco-trigger-menu');
  await expect(popup.getByText('账单记录', { exact: true })).toBeVisible();
  await expect(popup.getByText('退款中心', { exact: true })).toHaveCount(0);
  await sidebar.getByRole('button', { name: '展开侧栏', exact: true }).click();
  await expect(sidebar).toHaveCSS('width', '200px');
  await expect(title).toBeVisible();
  await expect(titles).toHaveText(sectionNames);
  await expect(selected).toHaveText('账单记录');
  await expect(selected).toBeInViewport({ ratio: 1 });

  await page.getByRole('button', { name: '系统设置', exact: true }).click();
  const settings = page.locator('.setting-drawer-container');
  await expect(settings).toBeVisible();
  await expect(settings.getByText('菜单自动折叠')).toHaveCount(0);
});

test('短视口独立滚动到侧栏末尾，键盘重新展开后选中项仍可见', async ({ page }) => {
  await page.clock.install();
  await page.setViewportSize({ width: 1440, height: 440 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await page.route('**/api/v2/client/auth/info', (route) =>
    route.fulfill({ json: { code: 0, data: { ...USER_INFO, features: { auto_refund: true } } } }),
  );
  await page.goto('/client/services');

  const sidebar = page.locator('.side-nav-shell');
  const title = sidebar.locator('.side-nav-title');
  const toggle = sidebar.locator('.side-nav-toggle');
  const selected = sidebar.locator('.arco-menu-item.arco-menu-selected');
  const lastEntry = sidebar.locator('.arco-menu-item').last();
  const trades = sidebar.getByRole('group', { name: '交易记录', exact: true });
  const content = page.locator('#main-content');
  const mainScroll = () =>
    content.evaluate((element) => [
      window.scrollY,
      element.scrollTop,
      element.querySelector('.turaidc-console-arco-layout')?.scrollTop,
    ]);

  await expect(trades.locator('.arco-menu-item')).toHaveText([...sectionItems.交易记录, '退款中心']);
  await expect(lastEntry).toHaveText('AI 助手');
  await expect(lastEntry).not.toBeInViewport();
  await expect(title).toBeInViewport({ ratio: 1 });
  await expect(toggle).toBeInViewport({ ratio: 1 });
  await expect(selected).toBeInViewport({ ratio: 1 });
  await selected.hover();
  const titleBefore = (await title.boundingBox())!;
  const toggleBefore = (await toggle.boundingBox())!;
  const scrollBefore = await mainScroll();
  expect(titleBefore.y).toBe((await sidebar.boundingBox())!.y);
  expect(
    await sidebar.evaluate((element) => Number.parseFloat(getComputedStyle(element).transitionDuration)),
  ).toBeLessThan(0.001);

  await page.mouse.wheel(0, 2000);
  await expect(lastEntry).toBeInViewport({ ratio: 1 });
  // 跨过组件的延迟定位时间后，用户的滚动位置也应保留。
  await page.clock.fastForward(600);
  await expect(lastEntry).toBeInViewport({ ratio: 1 });
  const lastBox = (await lastEntry.boundingBox())!;
  expect(lastBox.y + lastBox.height).toBeLessThanOrEqual(toggleBefore.y);
  expect(await title.boundingBox()).toEqual(titleBefore);
  expect(await toggle.boundingBox()).toEqual(toggleBefore);
  expect(await mainScroll()).toEqual(scrollBefore);

  await sidebar.getByText('API 凭据', { exact: true }).click();
  await expect(page).toHaveURL(/\/client\/api-keys$/);
  await expect(selected).toHaveText('API 凭据');
  await sidebar.getByRole('button', { name: '收起侧栏', exact: true }).press('Enter');
  await expect(sidebar).toHaveCSS('width', '64px');
  await expect(sidebar.getByRole('button', { name: '展开侧栏', exact: true })).toBeFocused();
  await page.keyboard.press('Space');
  await expect(sidebar).toHaveCSS('width', '200px');
  await expect(sidebar.getByRole('button', { name: '收起侧栏', exact: true })).toBeFocused();
  await expect(selected).toHaveText('API 凭据');
  await expect(selected).toBeInViewport({ ratio: 1 });
});

test('平板保留紧凑侧栏，手机从全局菜单进入业务', async ({ page }) => {
  await page.setViewportSize({ width: 900, height: 800 });
  await page.goto('/client/services');

  const sidebar = page.locator('.side-nav-shell');
  await expect(sidebar).toHaveCSS('width', '64px');
  await expect(sidebar.locator('.side-nav-title')).toBeHidden();
  await expect(sidebar.locator('.side-nav-toggle')).toBeHidden();
  await expect(sidebar.locator('.arco-menu-pop-header').filter({ hasText: '商品与服务' })).toBeVisible();

  await page.setViewportSize({ width: 390, height: 844 });
  await expect(sidebar).toBeHidden();
  await page.locator('.console-header-menu-toggle').click();
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  await navigation.getByRole('link', { name: '账单记录', exact: true }).click();
  await expect(page).toHaveURL(/\/client\/invoices$/);
  await expect(navigation).toBeHidden();
});
