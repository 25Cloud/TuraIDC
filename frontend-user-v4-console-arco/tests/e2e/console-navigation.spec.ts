import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, SERVICES, USER_INFO } from './helpers/serviceList';

async function prepare(page: Page, { id = 41, brandColor = '#165dff' } = {}) {
  await mockServicesApi(page);
  await page.route('**/api/v2/client/auth/info', (route) =>
    route.fulfill({ json: { code: 0, data: { ...USER_INFO, id } } }),
  );
  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({ json: { code: 0, data: { site_name: '风尚云', brand_primary_color: brandColor } } }),
  );
}

test('导航覆盖内容而不推挤页面，顶栏保持可用', async ({ page, isMobile }, testInfo) => {
  const errors: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await prepare(page);
  await page.goto('/client/dashboard');
  const top = page.locator('.console-header-bar');
  const toggle = top.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  const mask = page.locator('.console-navigation__mask');
  const input = navigation.getByRole('textbox', { name: '搜索控制台功能' });
  const content = page.locator('#main-content');

  await expect(top).toHaveCSS('font-size', '12px');
  await expect(top).toHaveJSProperty('offsetHeight', 50);
  await expect(page.locator('.console-layout-sider')).toHaveCount(0);
  await expect(content).toBeVisible();
  for (const width of isMobile ? [390, 320] : [1912, 1440, 1224, 1024, 768]) {
    await page.setViewportSize({ width, height: 900 });
    const before = await content.boundingBox();
    await toggle.click();
    await expect(navigation).toBeVisible();
    await expect(input).toBeFocused();
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await expect(toggle).toHaveCSS('width', '48px');
    const glyph = toggle.locator('.console-menu-glyph span').first();
    await expect(glyph).toHaveCSS('animation-duration', '0.5s');
    await expect(glyph).toHaveCSS('animation-timing-function', 'ease-out');
    const account = top.getByRole('button', { name: USER_INFO.nickname, exact: true });
    const avatar = account.locator('.header-user-avatar');
    const accountBox = (await account.boundingBox())!;
    const avatarBox = (await avatar.boundingBox())!;
    expect(accountBox.x + accountBox.width).toBeLessThanOrEqual(width);
    expect(avatarBox.x + avatarBox.width).toBeLessThanOrEqual(accountBox.x + accountBox.width);
    if (!isMobile) {
      const accountText = (await account.locator('.header-user-text').boundingBox())!;
      expect(accountText.x + accountText.width).toBeLessThanOrEqual(avatarBox.x);
    }
    await expect(navigation).toHaveCSS('font-size', '14px');
    await expect(mask).toHaveCSS('background-color', 'rgba(0, 0, 0, 0.6)');
    await expect.poll(async () => (await navigation.boundingBox())?.x).toBe(0);
    const box = (await navigation.boundingBox())!;
    expect(box.y).toBe(50);
    const expectedWidth = width <= 768 ? width : width <= 1024 ? width / 2 : Math.min(1233, width - 20);
    expect(box.width).toBe(expectedWidth);
    expect(box.y + box.height).toBe(900);
    for (const column of ['rail', 'main']) {
      const columnBox = (await navigation.locator(`.console-navigation__${column}`).boundingBox())!;
      expect(columnBox.y).toBe(box.y);
      expect(columnBox.height).toBe(box.height);
    }
    expect(await content.boundingBox()).toEqual(before);
    const view = await page.evaluate(() => [document.documentElement.scrollWidth, innerWidth]);
    expect(view[0]).toBeLessThanOrEqual(view[1]);
    if (width === 1912) {
      await expect(navigation.locator('.console-navigation__rail')).toHaveCSS('width', '240px');
      await expect(navigation.locator('.console-navigation__index')).toHaveCSS('width', '200px');
    }
    await page.screenshot({ path: testInfo.outputPath(`导航-${width}.png`) });
    if (box.width === width) await navigation.getByRole('button', { name: '关闭菜单', exact: true }).click();
    else await mask.click({ position: { x: width - 8, y: 50 } });
    await expect(navigation).toBeHidden();
    await expect(toggle).toBeFocused();
  }
  expect(errors).toEqual([]);
});

test('鼠标停留展开，快速扫过不触发，触屏仍可点开', async ({ page, isMobile }) => {
  await prepare(page);
  await page.goto('/client/dashboard');
  await page.clock.install();
  const toggle = page.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });

  await expect(toggle).toBeVisible();
  await page.clock.runFor(450);
  await expect(toggle).toHaveAttribute('aria-expanded', 'false');
  await toggle.hover();
  if (isMobile) {
    await page.clock.runFor(450);
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');
    await toggle.tap();
  } else {
    await page.mouse.move(90, 90);
    await page.clock.runFor(450);
    await expect(toggle).toHaveAttribute('aria-expanded', 'false');

    await toggle.hover();
    await page.clock.runFor(450);
    await expect(toggle).toHaveAttribute('aria-expanded', 'true');
    await page.mouse.move(24, 90);
    await page.clock.runFor(450);
  }

  await expect(navigation).toBeVisible();
  await expect(navigation.getByRole('textbox', { name: '搜索控制台功能' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(navigation).toBeHidden();
  await expect(toggle).toBeFocused();

  if (!isMobile) {
    await toggle.hover();
    await page.clock.runFor(450);
    await expect(navigation).toBeVisible();
    await toggle.click();
    await page.mouse.move(26, 25);
    await page.clock.runFor(450);
    await expect(navigation).toBeHidden();
  }
});

test('导航可搜索、按分类打开真实页面并收藏，权限关闭的入口不显示', async ({ page, isMobile }) => {
  await prepare(page);
  await page.goto('/client/services');
  const toggle = page.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  const input = navigation.getByRole('textbox', { name: '搜索控制台功能' });
  const rail = navigation.locator('.console-navigation__rail');
  const groupLinks = navigation.locator('.console-navigation__group');

  await toggle.press('Enter');
  await expect(input).toBeFocused();
  await input.fill('退款中心');
  await expect(navigation.getByText('没有匹配的功能')).toBeVisible();
  await input.fill('账单记录');
  const star = navigation.getByRole('button', { name: '收藏账单记录', exact: true });
  await star.focus();
  await star.press('Enter');
  await expect(rail.getByRole('link', { name: '账单记录' })).toBeVisible();
  await expect(navigation.getByRole('button', { name: '取消收藏账单记录' })).toHaveAttribute('aria-pressed', 'true');
  await input.press('Enter');
  await expect(page).toHaveURL(/\/client\/invoices$/);
  await expect(navigation).toBeHidden();
  if (!isMobile)
    await expect(page.locator('.side-nav-menu .arco-menu-item.arco-menu-selected')).toContainText('账单记录');

  await toggle.click();
  await rail.getByRole('button', { name: '我的资源' }).click();
  await expect(groupLinks.getByRole('link', { name: '我的实例' })).toBeVisible();
  await rail.getByRole('button', { name: '最近访问' }).click();
  await expect(groupLinks.getByRole('link', { name: '账单记录' })).toHaveAttribute('aria-current', 'page');
  await navigation.getByRole('button', { name: '关闭菜单', exact: true }).focus();
  await page.keyboard.press('Escape');
  await expect(navigation).toBeHidden();
  await expect(toggle).toBeFocused();

  await page.reload();
  await toggle.click();
  await rail.getByRole('button', { name: '我的收藏' }).click();
  await expect(groupLinks.getByRole('link', { name: '账单记录' })).toHaveAttribute('href', '/client/invoices');
  const remove = navigation.getByRole('button', { name: '取消收藏账单记录' });
  await remove.focus();
  await remove.press('Enter');
  await expect(groupLinks.getByRole('link', { name: '账单记录' })).toHaveCount(0);
  await expect(navigation.getByText('暂无收藏').first()).toBeVisible();
});

test('顶栏搜索直接匹配功能、实例名称与 IP，按键可选中真实入口', async ({ page, isMobile }, testInfo) => {
  await prepare(page);
  await page.goto('/client/services');
  const top = page.locator('.console-header-bar');
  const trigger = top.getByRole('button', { name: '搜索功能、实例名称或 IP' });
  const search = top.getByRole('search');
  const input = search.getByRole('textbox');
  await expect(trigger).toBeVisible();
  await page.keyboard.press('/');
  await expect(input).toBeFocused();
  await expect(page.getByRole('dialog', { name: '应用导航' })).toBeHidden();
  await expect(search.getByRole('link', { name: '账单记录' })).toHaveAttribute('href', '/client/invoices');
  await expect(search).toHaveCSS('background-image', /header-search.*\.png/);
  await expect(search).toHaveCSS('width', isMobile ? '390px' : '642px');
  await page.screenshot({ path: testInfo.outputPath('顶栏搜索.png') });
  await input.fill('退款中心');
  await expect(search.getByRole('status')).toHaveText('没有匹配的功能或实例');
  await input.fill('192.0.2.11');
  const instance = search.getByRole('link', { name: /香港云服务器 2C4G · ID 101/ });
  await expect(instance).toHaveAttribute('href', '/client/services/101');
  await input.press('ArrowDown');
  await expect(instance).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(input).toBeFocused();
  await input.fill('上海云服务器');
  await expect(instance).toHaveCount(0);
  await expect(search.getByRole('link', { name: /上海云服务器/ })).toHaveAttribute('href', '/client/services/102');
  await search.getByRole('button', { name: '清空' }).click();
  await expect(input).toBeFocused();
  await expect(input).toHaveValue('');
  await input.press('Escape');
  await expect(search).toBeHidden();
  await expect(trigger).toBeFocused();
  if (isMobile) await trigger.tap();
  else await trigger.click();
  await expect(input).toBeFocused();
  await input.fill('账单记录');
  await input.press('Enter');
  await expect(page).toHaveURL(/\/client\/invoices$/);
  await expect(search).toBeHidden();
});

test('顶栏搜索忽略旧响应，保留独立的总览搜索和原有菜单', async ({ page, isMobile }) => {
  await prepare(page);
  let resolveOld!: () => void;
  const old = new Promise<void>((resolve) => {
    resolveOld = resolve;
  });
  await page.route('**/api/v2/client/services?*', async (route) => {
    if (new URL(route.request().url()).searchParams.get('keyword') !== '香港') return route.fallback();
    await old;
    return route.fulfill({ json: { code: 0, data: { list: [SERVICES.vps[0]], total: 1 } } });
  });
  await page.goto('/client/dashboard');
  const dashboard = page.locator('.dashboard-search input');
  await dashboard.fill('账单');
  await dashboard.press('/');
  await expect(dashboard).toHaveValue('账单/');
  const top = page.locator('.console-header-bar');
  const search = top.getByRole('search');
  const input = search.getByRole('textbox');
  await top.locator('.header-navigation-search').click();
  await expect(input).toHaveValue('');
  const matchOld = (url: URL) => url.searchParams.get('keyword') === '香港';
  const request = page.waitForRequest((req) => matchOld(new URL(req.url())));
  await input.fill('香港');
  await request;
  await input.fill('上海');
  await expect(search.getByRole('link', { name: /上海云服务器/ })).toBeVisible();
  const response = page.waitForResponse((res) => matchOld(new URL(res.url())));
  resolveOld();
  await (await response).finished();
  await expect(search.getByRole('link', { name: /香港云服务器/ })).toHaveCount(0);
  await expect(search.getByRole('link', { name: /上海云服务器/ })).toBeVisible();
  if (isMobile) await page.setViewportSize({ width: 320, height: 640 });
  await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth - innerWidth)).toBe(0);
  await page.mouse.click(8, 500);
  await expect(search).toBeHidden();
  await expect(dashboard).toHaveValue('账单/');
  await top.locator('.console-header-menu-toggle').click();
  await expect(page.getByRole('dialog', { name: '应用导航' }).getByRole('textbox')).toBeFocused();
});

test('支持和费用菜单可悬停、点击与键盘展开，余额显隐同步且过滤未启用入口', async ({ page, isMobile }, testInfo) => {
  await prepare(page);
  await page.goto('/client/dashboard');
  const top = page.locator('.console-header-bar');
  const shortcuts = top.getByRole('navigation', { name: '顶栏快捷入口' });
  if (isMobile) {
    await expect(shortcuts).toBeHidden();
    await page.setViewportSize({ width: 1024, height: 768 });
  }
  const support = shortcuts.getByRole('button', { name: '支持', exact: true });
  const cost = shortcuts.getByRole('button', { name: '费用', exact: true });
  const panel = shortcuts.getByRole('group', { name: '支持' });
  const billing = shortcuts.getByRole('group', { name: '费用' });
  const tickets = panel.getByRole('link', { name: '工单支持' });
  await expect(support).toHaveCSS('width', '48px');
  if (isMobile) await support.tap();
  else await support.hover();
  await expect(panel).toHaveCSS('width', '200px');
  await expect(tickets).toHaveAttribute('href', '/client/tickets');
  await expect(panel.getByRole('link', { name: '帮助中心' })).toHaveAttribute('href', '/client/help');
  await expect(panel.getByRole('link', { name: '系统公告' })).toHaveAttribute('href', '/client/notices');
  if (!isMobile) {
    await tickets.hover();
    await expect(panel).toBeVisible();
    await page.mouse.move(24, 520);
    await expect(panel).toBeHidden();
    await cost.hover();
  } else {
    await cost.tap();
  }
  await expect(billing).toHaveCSS('width', '374px');
  await expect(panel).toBeHidden();
  await expect(billing.getByRole('link', { name: '在线充值' })).toHaveAttribute('href', '/client/recharge');
  await expect(billing.getByText('退款中心')).toHaveCount(0);
  await expect(billing.getByRole('link', { name: '账单记录' })).toHaveAttribute('href', '/client/invoices');
  await expect
    .poll(async () => {
      const box = (await billing.boundingBox())!;
      return [box.y, box.width, box.x + box.width];
    })
    .toEqual([49, 374, page.viewportSize()!.width - 5]);
  await page.screenshot({ path: testInfo.outputPath('顶栏费用.png') });
  await billing.getByRole('button', { name: '隐藏余额' }).click();
  await expect(billing).toContainText('••••');
  await expect(top.locator('.header-user-balance')).toContainText('••••');
  await expect(page.locator('.dashboard-account').getByRole('button', { name: '显示余额' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(cost).toBeFocused();
  await expect(billing).toBeHidden();
  await support.press('ArrowDown');
  await expect(tickets).toBeFocused();
  await tickets.press('ArrowDown');
  await expect(panel.getByRole('link', { name: '帮助中心' })).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page).toHaveURL(/\/client\/help$/);
  await expect(panel).toBeHidden();
});

test('顶栏快捷入口与搜索遵循已启用权限，切换时只保留当前面板', async ({ page, isMobile }) => {
  await prepare(page);
  await page.route('**/api/v2/client/auth/info', (route) =>
    route.fulfill({ json: { code: 0, data: { ...USER_INFO, features: { auto_refund: true } } } }),
  );
  if (isMobile) await page.setViewportSize({ width: 1024, height: 600 });
  await page.goto('/client/dashboard');
  const top = page.locator('.console-header-bar');
  const billing = top.getByRole('group', { name: '费用' });
  const search = top.getByRole('search');
  await top.getByRole('button', { name: '费用', exact: true }).click();
  await expect(billing.getByRole('link', { name: '退款中心' })).toHaveAttribute('href', '/client/refunds');
  await page.keyboard.press('/');
  await expect(billing).toBeHidden();
  await search.getByRole('textbox').fill('退款中心');
  await expect(search.getByRole('link', { name: '退款中心' })).toHaveAttribute('href', '/client/refunds');
  await top.locator('.console-header-menu-toggle').click();
  await expect(search).toBeHidden();
  await expect(page.getByRole('dialog', { name: '应用导航' }).getByRole('textbox')).toBeFocused();
});

test('开启减少动态效果时不播放导航动画，焦点不会跑到页面背后', async ({ page }) => {
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await prepare(page);
  await page.goto('/client/dashboard');
  const toggle = page.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  await toggle.click();
  expect(
    await navigation.evaluate((element) => Number.parseFloat(getComputedStyle(element).transitionDuration)),
  ).toBeLessThan(0.001);
  await expect(toggle.locator('.console-menu-glyph span').first()).toHaveCSS('animation-name', 'none');
  const first = navigation.getByRole('button', { name: '全部功能' });
  await first.focus();
  await page.keyboard.press('Shift+Tab');
  await expect
    .poll(() => page.evaluate(() => Boolean(document.activeElement?.closest('#console-global-navigation'))))
    .toBe(true);
  await page.keyboard.press('Tab');
  await expect(first).toBeFocused();
});

test('导航和总览沿用控制台的统一字体与浅色层级', async ({ page, isMobile }) => {
  await prepare(page);
  await page.goto('/client/dashboard');
  const top = page.locator('.console-header-bar');
  const toggle = top.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  const accent = 'rgb(0, 82, 217)';
  const ink = 'rgba(0, 0, 0, 0.9)';
  const secondary = 'rgba(0, 0, 0, 0.7)';
  const rule = 'rgb(230, 233, 239)';
  const font = /Helvetica Neue.*Microsoft YaHei UI.*Microsoft YaHei.*SimSun.*Arial/i;

  await expect(top).toHaveCSS('font-family', font);
  await expect(top).toHaveCSS('line-height', '20px');
  await expect(top).toHaveCSS('border-bottom-color', 'rgb(233, 236, 241)');
  const dashboardHeading = page.getByRole('heading', { level: 1, name: '控制台总览' });
  await expect(dashboardHeading).toHaveCSS('color', ink);
  await expect(page.locator('.dashboard-search .arco-input')).toHaveCSS('font-size', isMobile ? '16px' : '14px');
  await expect(page.locator('html')).toHaveAttribute('theme-color', '#0052d9');
  if (!isMobile) {
    await expect(top.locator('.header-home-link')).toHaveCSS('color', ink);
    await expect(top.locator('.header-navigation-search')).toHaveCSS('color', 'rgba(0, 0, 0, 0.5)');
  }

  await toggle.click();
  await expect(toggle).toHaveCSS('background-color', accent);
  await expect(navigation).toHaveCSS('font-family', font);
  const rail = navigation.getByRole('button', { name: '全部功能', exact: true });
  await expect(rail).toHaveCSS('color', ink);
  await expect(rail).toHaveCSS('background-color', 'rgb(247, 248, 251)');
  const input = navigation.getByRole('textbox', { name: '搜索控制台功能' });
  await expect(input).toHaveCSS('font-family', font);
  await expect(input).toHaveCSS('font-size', isMobile ? '16px' : '14px');
  await expect(input).toHaveCSS('color', ink);
  expect(await input.evaluate((element) => getComputedStyle(element, '::placeholder').color)).toBe(
    'rgba(0, 0, 0, 0.5)',
  );
  await expect(navigation.locator('.arco-input-wrapper')).toHaveCSS('border-bottom-color', accent);
  const group = navigation.getByRole('heading', { name: '商品与服务' });
  await expect(group).toHaveCSS('line-height', '22px');
  await expect(group).toHaveCSS('font-weight', '600');
  await expect(group).toHaveCSS('color', accent);
  await expect(group).toHaveCSS('border-bottom-color', rule);
  const services = navigation.getByRole('link', { name: '我的实例' });
  await expect(services).toHaveCSS('color', secondary);
  if (!isMobile) {
    await expect(navigation.getByRole('navigation').getByRole('button', { name: '商品与服务' })).toHaveCSS(
      'color',
      secondary,
    );
  }
  await services.click();
  await expect(page).toHaveURL(/\/client\/services$/);
  if (!isMobile) {
    const active = page.locator('.side-nav-menu .arco-menu-item.arco-menu-selected');
    await expect(active).toHaveText('我的实例');
    await expect(active).toHaveCSS('font-family', font);
    await expect(active).toHaveCSS('color', ink);
    await expect(active).toHaveCSS('background-color', 'rgb(229, 236, 255)');
  }
});

test('深色及站点自定义主色仍走现有主题', async ({ page, isMobile }) => {
  await prepare(page, { brandColor: '#6f3cc3' });
  await page.goto('/client/services');
  const toggle = page.locator('.console-header-menu-toggle');
  const navigation = page.getByRole('dialog', { name: '应用导航' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', '#6f3cc3');
  const selected = page.locator('.side-nav-menu .arco-menu-item.arco-menu-selected');
  if (!isMobile) await expect(selected).toHaveCSS('background-color', 'rgb(245, 232, 255)');
  await toggle.click();
  await expect(toggle).toHaveCSS('background-color', 'rgb(111, 60, 195)');
  await page.keyboard.press('Escape');

  await page.getByRole('button', { name: '系统设置' }).click();
  const settings = page.locator('.setting-drawer-container');
  await settings
    .locator('.setting-mode-option')
    .filter({ hasText: /^深色$/ })
    .click();
  await settings.locator('.arco-drawer-close-btn').click();
  await expect(page.locator('body')).toHaveAttribute('arco-theme', 'dark');
  if (!isMobile) {
    await expect(page.locator('.side-nav-shell')).toHaveCSS('background-color', 'rgb(28, 36, 50)');
    await expect(selected).toHaveCSS('color', 'rgb(231, 237, 247)');
    await expect(selected).not.toHaveCSS('background-color', 'rgb(245, 232, 255)');
  }
  await topSearchInDarkMode(page);
  await toggle.click();
  await expect(navigation).toHaveCSS('background-color', 'rgb(28, 36, 50)');
  await expect(navigation.getByRole('button', { name: '全部功能', exact: true })).toHaveCSS(
    'color',
    'rgb(231, 237, 247)',
  );
  await expect(navigation.getByRole('heading', { name: '商品与服务' })).not.toHaveCSS('color', 'rgb(0, 82, 217)');
});

async function topSearchInDarkMode(page: Page) {
  const top = page.locator('.console-header-bar');
  await top.locator('.header-navigation-search').click();
  await expect(top.getByRole('search')).toHaveCSS('background-image', 'none');
  await expect(top.getByRole('search')).toHaveCSS('background-color', 'rgb(28, 36, 50)');
  await page.keyboard.press('Escape');
  await expect(top.getByRole('search')).toBeHidden();
}
