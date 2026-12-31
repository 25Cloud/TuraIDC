import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi, SERVICES } from './helpers/serviceList';

async function mockDashboardApi(
  page: Page,
  { failCharts = false, emptyCharts = false, failSummary = false, emptyResources = false } = {},
) {
  await mockServicesApi(page);
  const date = await page.evaluate(() => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
  });
  const requests = { invoices: 0, balanceLogs: 0, resources: 0, finance: 0 };

  await page.route('**/api/v2/site/**', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          site_name: '风尚云',
          brand_primary_color: '#165dff',
          support_group_title: '验收专用 QQ 群',
          support_group_qr: '/e2e-qq-group.svg',
          support_group_link: '/e2e-qq-group',
        },
      },
    }),
  );
  await page.route('**/api/v2/client/finance/ledger/summary?*', (route) => {
    requests.finance += 1;
    if (failSummary && requests.finance <= 2) return route.fulfill({ status: 500, json: { code: 500 } });
    return route.fulfill({
      json: {
        code: 0,
        data: { cash_balance: '120.50', recharge_in: '200.00', invoice_payment_out: '79.50', unpaid_count: 2 },
      },
    });
  });
  await page.route('**/api/v2/client/services/grouped-overview', (route) => {
    requests.resources += 1;
    if (failSummary && requests.resources <= 2) return route.fulfill({ status: 500, json: { code: 500 } });
    return route.fulfill({
      json: {
        code: 0,
        data: emptyResources
          ? { total: 0, category_total: 0, catalog_types: [], list: [] }
          : {
              total: 3,
              category_total: 2,
              catalog_types: [
                { label: '云服务器', value: 'vps', count: 2 },
                { label: '游戏云', value: 'dedicated', count: 1 },
              ],
              list: [
                { key: 'vps', title: '云服务器', product_type: 'cloud_server', active_count: 2, expiring_count: 2 },
                { key: 'dedicated', title: '游戏云', product_type: 'game_cloud', active_count: 0, pending_count: 1 },
              ],
            },
      },
    });
  });
  // 分组的到期数可能含已过期实例，列表只返回未来七天内到期的记录。
  await page.route('**/api/v2/client/services?*', (route) => {
    const params = new URL(route.request().url()).searchParams;
    if (params.get('quick_filter') !== 'expiring_7d') return route.fallback();
    const list = emptyResources ? [] : SERVICES.vps.slice(0, 1);
    return route.fulfill({ json: { code: 0, data: { list, total: list.length } } });
  });
  await page.route('**/api/v2/client/coupons/summary', (route) =>
    route.fulfill({ json: { code: 0, data: { available: 3, total: 5 } } }),
  );
  await page.route('**/api/v2/client/notices?*', (route) =>
    route.fulfill({
      json: { code: 0, data: { list: [{ id: 11, title: '网络维护公告', publish_at: `${date} 09:00:00` }] } },
    }),
  );
  await page.route('**/api/v2/client/help-articles?*', (route) =>
    route.fulfill({
      json: { code: 0, data: { list: [{ id: 21, title: '实例续费指南', publish_at: `${date} 09:00:00` }] } },
    }),
  );
  await page.route('**/api/v2/client/balance-logs?*', (route) => {
    requests.balanceLogs += 1;
    // 首次请求和请求层自动重试都失败后，才验证页面提供的重试入口。
    if (failCharts && requests.balanceLogs <= 2) return route.fulfill({ status: 500, json: { code: 500 } });
    const list = emptyCharts ? [] : [{ change_amount: '-19.50', created_at: `${date} 09:00:00` }];
    return route.fulfill({ json: { code: 0, data: { list } } });
  });
  await page.route('**/api/v2/client/invoices?*', async (route) => {
    if (new URL(route.request().url()).searchParams.get('status') !== '1') return route.fallback();
    requests.invoices += 1;
    if (failCharts && requests.invoices <= 2) return route.fulfill({ status: 500, json: { code: 500 } });
    const list = emptyCharts ? [] : [{ id: 41, paid_amount: '79.50', paid_at: `${date} 09:00:00` }];
    return route.fulfill({ json: { code: 0, data: { list } } });
  });

  return requests;
}

async function expectFits(page: Page) {
  const content = page.locator('.dashboard-content');
  await expect(content).toBeVisible();
  await expect
    .poll(() =>
      content.evaluate((element) => {
        const root = document.documentElement;
        return Math.max(root.scrollWidth - root.clientWidth, element.scrollWidth - element.clientWidth);
      }),
    )
    .toBe(0);
}

test('总览保留真实业务入口和数据，主辅区按视口重排', async ({ page, isMobile }, testInfo) => {
  const errors: string[] = [];
  const tencentRequests: string[] = [];
  const removedGroupRequests: string[] = [];
  page.on('pageerror', (error) => errors.push(error.message));
  page.on('request', (request) => {
    const url = new URL(request.url());
    if (url.hostname === 'cloudcache.tencent-cloud.com') tencentRequests.push(url.href);
    if (url.pathname.startsWith('/e2e-qq-group')) removedGroupRequests.push(url.pathname);
  });
  await mockDashboardApi(page);
  await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });

  const dashboard = page.locator('.client-dashboard');
  const search = dashboard.getByRole('search');
  const products = dashboard.getByRole('region', { name: '我的资源' });
  const shortcuts = products.locator('.dashboard-recent');
  const announcement = dashboard.locator('.dashboard-notice');
  const account = dashboard.getByRole('region', { name: '账户概况' });
  const todo = dashboard.getByRole('region', { name: '待办事项' });
  const year = dashboard.getByRole('region', { name: '今年消费', exact: true });
  const recent = dashboard.getByRole('region', { name: '近 7 天每日消费', exact: true });
  const messages = dashboard.getByRole('region', { name: '消息中心' });
  const secondary = dashboard.locator('.dashboard-secondary');

  await expect(dashboard.getByRole('heading', { level: 1, name: '控制台总览' })).toBeVisible();
  await expect(dashboard).toHaveCSS('background-color', 'rgb(247, 248, 251)');
  await expect(dashboard).toHaveCSS('background-image', /overview-welcome.*\.png/);
  await expect(announcement.getByRole('link', { name: '网络维护公告' })).toHaveAttribute('href', '/client/notices/11');
  await expect(dashboard.locator('.dashboard-intro__star')).toHaveJSProperty('naturalWidth', 32);
  const productIcon = products.locator('.product-tile__image--light');
  await expect(productIcon).toHaveJSProperty('naturalWidth', 32);
  expect(await productIcon.evaluate((img: HTMLImageElement) => new URL(img.currentSrc).origin)).toBe(
    new URL(page.url()).origin,
  );
  await expect(account).toContainText('120.50');
  await expect(account).toContainText('已实名');
  await expect(account.getByText('可用优惠券')).toBeVisible();
  await expect(account.getByRole('link', { name: '在线充值' })).toHaveAttribute('href', '/client/recharge');
  await expect(todo.getByRole('link', { name: '待支付账单：2 项，需要处理' })).toHaveAttribute(
    'href',
    '/client/invoices',
  );
  await expect(year.getByRole('img', { name: /¥79\.50/ })).toBeVisible();
  await expect(recent.getByRole('img', { name: /¥19\.50/ })).toBeVisible();
  await expect(messages.getByRole('link', { name: /网络维护公告/ })).toHaveAttribute('href', '/client/notices/11');
  await expect(secondary.getByRole('region')).toHaveCount(3);
  await expect(dashboard.getByText('验收专用 QQ 群')).toHaveCount(0);
  await expect(dashboard.locator('[href="/e2e-qq-group"]')).toHaveCount(0);
  await expect(shortcuts.getByRole('link')).toHaveCount(4);

  for (const width of isMobile ? [390, 320] : [1912, 1440, 1224]) {
    await page.setViewportSize({ width, height: isMobile ? 844 : 900 });
    await expectFits(page);
    await expect(account).toHaveCSS('border-radius', '0px');
    const [searchBox, accountBox, productBox, todoBox, chartBox, messageBox] = await Promise.all(
      [search, account, products, todo, year, messages].map((locator) => locator.boundingBox()),
    );
    expect(searchBox && accountBox && productBox && todoBox && chartBox && messageBox).toBeTruthy();
    expect(searchBox!.height).toBe(56);
    expect(searchBox!.y).toBeLessThan(productBox!.y);
    expect(chartBox!.y).toBeGreaterThan(messageBox!.y + messageBox!.height);
    if (isMobile) {
      expect(accountBox!.y).toBeGreaterThan(productBox!.y + productBox!.height);
      expect(todoBox!.y).toBeGreaterThan(accountBox!.y + accountBox!.height);
      expect((await shortcuts.getByRole('link').first().boundingBox())!.height).toBeGreaterThanOrEqual(44);
    } else {
      expect(accountBox!.x).toBeGreaterThan(productBox!.x + productBox!.width);
      expect(accountBox!.y).toBe(searchBox!.y);
      expect(searchBox!.x).toBe(32);
      expect(messageBox!.y).toBe(todoBox!.y);
      expect(messageBox!.width).toBeCloseTo(todoBox!.width, 1);
      expect(messageBox!.x + messageBox!.width).toBeCloseTo(accountBox!.x + accountBox!.width, 1);
    }
    await page.screenshot({ path: testInfo.outputPath(`dashboard-${width}.png`), fullPage: true });
  }

  const quickTab = products.locator('.arco-tabs-tab').filter({ hasText: /^快捷入口$/ });
  await quickTab.focus();
  await quickTab.press('Enter');
  await expect(products.locator('.quick-grid').getByRole('link')).toHaveCount(8);
  await products
    .locator('.arco-tabs-tab')
    .filter({ hasText: /^我的资源$/ })
    .click();
  const helpTab = messages.locator('.arco-tabs-tab').filter({ hasText: /^帮助中心$/ });
  await helpTab.focus();
  await helpTab.press('Enter');
  await expect(helpTab).toHaveClass(/arco-tabs-tab-active/);
  await expect(messages.getByRole('link', { name: /实例续费指南/ })).toHaveAttribute('href', '/client/help/21');
  await expect(messages.locator('.message-row--help img')).toHaveJSProperty('naturalWidth', 48);
  const invoiceBar = year.getByRole('img', { name: /¥79\.50/ });
  await invoiceBar.focus();
  await expect(page.getByRole('tooltip')).toContainText('¥79.50');
  await invoiceBar.press('Escape');
  await expect(page.getByRole('tooltip')).toBeHidden();
  const productLink = products.getByRole('link', { name: /云服务器/ });
  await productLink.focus();
  await productLink.press('Enter');
  await expect(page).toHaveURL(/\/client\/services\?catalog_type=vps$/);
  expect(errors).toEqual([]);
  expect(tencentRequests).toEqual([]);
  expect(removedGroupRequests).toEqual([]);
});

test('首页搜索遵守菜单权限并同步最近访问', async ({ page }) => {
  await mockDashboardApi(page);
  await page.goto('/client/dashboard');
  const dashboard = page.locator('.client-dashboard');
  const input = dashboard.getByRole('search').getByRole('textbox');

  await input.fill('退款中心');
  await expect(dashboard.getByRole('search').getByRole('status')).toHaveText('没有匹配的功能');
  await input.fill('192.0.2.11');
  const instance = dashboard.getByRole('link', { name: /香港云服务器 2C4G · ID 101/ });
  await expect(instance).toHaveAttribute('href', '/client/services/101');
  await input.fill('上海云服务器');
  await expect(instance).toHaveCount(0);
  await expect(dashboard.getByRole('link', { name: /上海云服务器 4C8G · ID 102/ })).toBeVisible();
  await input.fill('云服务器');
  const result = dashboard.getByRole('navigation', { name: '搜索结果' }).getByRole('link', { name: '云服务器' });
  await expect(result).toHaveAttribute('href', '/client/services?catalog_type=vps');
  await result.focus();
  await result.press('Escape');
  await expect(input).toBeFocused();
  await expect(result).toBeHidden();

  await input.fill('云服务器');
  await input.press('Enter');
  await expect(page).toHaveURL(/\/client\/services\?catalog_type=vps$/);
  await page.goBack();
  const recent = dashboard.getByRole('navigation', { name: '最近访问', exact: true });
  await expect(recent.getByRole('link', { name: '我的实例' })).toHaveAttribute('href', '/client/services');
});

test('七天到期数量对齐实例列表，可以清除筛选', async ({ page }) => {
  await mockDashboardApi(page);
  await page.goto('/client/dashboard');
  const status = page.getByRole('region', { name: '实例概况' });
  await expect(status).toContainText('已开通 2');
  await expect(status).toContainText('开通中或已暂停 1');
  await expect(status.getByRole('link', { name: '7 天内到期 1' })).toHaveAttribute(
    'href',
    '/client/services?quick_filter=expiring_7d',
  );
  const expiry = page.getByRole('link', { name: '即将到期实例：1 项，需要处理' });
  await expect(expiry).toHaveAttribute('href', '/client/services?quick_filter=expiring_7d');
  await expiry.click();
  await expect(page.locator('.service-row-card')).toHaveCount(1);
  await page.getByRole('button', { name: '清除到期筛选' }).click();
  await expect(page).toHaveURL(/\/client\/services$/);
  await expect(page.locator('.service-row-card')).toHaveCount(3);
});

test('总览余额显隐与收藏可跨刷新保留，并同步顶栏和全局菜单', async ({ page }) => {
  await mockDashboardApi(page);
  await page.goto('/client/dashboard');
  const account = page.getByRole('region', { name: '账户概况' });
  const headerBalance = page.locator('.header-user-balance');
  await expect(headerBalance).toContainText('¥0.00');
  await expect(account.getByRole('img', { name: /近 7 天每日消费.*19\.50/ })).toBeVisible();
  await account.getByRole('button', { name: '隐藏余额' }).click();
  await expect(account).not.toContainText('120.50');
  await expect(headerBalance).toContainText('••••');
  const strip = page.locator('.dashboard-recent');
  await strip.getByRole('button', { name: '收藏我的实例', exact: true }).click();
  await expect(page).toHaveURL(/\/client\/dashboard$/);
  await page.reload();
  await expect(account.getByRole('button', { name: '显示余额' })).toBeVisible();
  await expect(account).not.toContainText('120.50');
  await expect(headerBalance).toContainText('••••');
  await account.getByRole('button', { name: '显示余额' }).click();
  await expect(account).toContainText('120.50');
  await expect(headerBalance).toContainText('¥0.00');
  await expect(strip.getByRole('button', { name: '取消收藏我的实例' })).toHaveAttribute('aria-pressed', 'true');
  await page.locator('.console-header-menu-toggle').click();
  const menu = page.getByRole('dialog', { name: '应用导航' });
  await menu.getByRole('button', { name: '我的收藏' }).click();
  await menu.getByRole('button', { name: '取消收藏我的实例' }).click();
  await page.keyboard.press('Escape');
  await expect(strip.getByRole('button', { name: '收藏我的实例', exact: true })).toHaveAttribute(
    'aria-pressed',
    'false',
  );
});

test('多条公告可以暂停、翻页和关闭，减少动态效果时不自动播放', async ({ page }) => {
  await mockDashboardApi(page);
  await page.route('**/api/v2/client/notices?*', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          list: [
            { id: 11, title: '维护公告' },
            { id: 12, title: '升级公告' },
          ],
        },
      },
    }),
  );
  await page.goto('/client/dashboard');
  const notice = page.locator('.dashboard-notice');
  const rays = page.locator('.dashboard-sky__rays');
  await expect(rays).toHaveCSS('animation-duration', '36s');
  await notice.getByRole('button', { name: '暂停轮播' }).click();
  await expect(notice.getByRole('button', { name: '继续轮播' })).toBeVisible();
  await notice.getByRole('button', { name: '下一条公告' }).click();
  await expect(notice.getByRole('link', { name: '升级公告' })).toHaveAttribute('href', '/client/notices/12');
  await notice.getByRole('button', { name: '上一条公告' }).click();
  await expect(notice.getByRole('link', { name: '维护公告' })).toBeVisible();
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await expect(rays).toHaveCSS('animation-name', 'none');
  await expect(notice.getByRole('button', { name: /轮播/ })).toHaveCount(0);
  await expectFits(page);
  await notice.getByRole('button', { name: '关闭公告' }).click();
  await expect(notice).toHaveCount(0);
  await expect(page.getByRole('region', { name: '消息中心' }).getByText('维护公告')).toBeVisible();
});

test('资源和余额独立重试，空账户不出现预设资源', async ({ page }) => {
  const requests = await mockDashboardApi(page, { failSummary: true, emptyResources: true });
  await page.goto('/client/dashboard');
  const resources = page.getByRole('region', { name: '我的资源' });
  const account = page.getByRole('region', { name: '账户概况' });
  await expect(resources.getByRole('alert')).toHaveText('控制台数据加载失败');
  await expect(account.getByRole('alert')).toHaveText('控制台数据加载失败');
  await expect(account).not.toContainText('0.00');
  await expect(page.getByRole('link', { name: '待支付账单', exact: true })).toContainText('--');
  await resources.getByRole('button', { name: '重新加载' }).click();
  await expect(resources.getByText('当前还没有任何实例')).toBeVisible();
  await expect(resources.locator('.product-tile')).toHaveCount(0);
  await expect(account.getByRole('alert')).toBeVisible();
  await account.getByRole('button', { name: '重新加载' }).click();
  await expect(account).toContainText('120.50');
  expect(requests).toMatchObject({ resources: 3, finance: 3 });
});

test('消费图表分别显示请求失败、重试和空数据', async ({ page }) => {
  const requests = await mockDashboardApi(page, { failCharts: true, emptyCharts: true });
  await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });

  const year = page.getByRole('region', { name: '今年消费', exact: true });
  const recent = page.getByRole('region', { name: '近 7 天每日消费', exact: true });
  await expect(year.getByRole('alert')).toHaveText('控制台数据加载失败');
  await expect(recent.getByRole('alert')).toHaveText('控制台数据加载失败');
  await year.getByRole('button', { name: '重新加载' }).click();
  await expect(year.getByText('暂无今年消费数据')).toBeVisible();
  await expect(recent.getByRole('alert')).toBeVisible();
  await recent.getByRole('button', { name: '重新加载' }).click();
  await expect(recent.getByText('暂无消费记录')).toBeVisible();
  expect(requests).toMatchObject({ invoices: 3, balanceLogs: 3 });
});

test('总览沿用深色主题和四语文案', async ({ page }, testInfo) => {
  await mockDashboardApi(page);
  await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });
  const dashboard = page.locator('.client-dashboard');
  const heading = dashboard.getByRole('heading', { level: 1 });
  const panel = dashboard.getByRole('region', { name: '账户概况' });
  const lightBackground = await panel.evaluate((element) => getComputedStyle(element).backgroundColor);
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.getByRole('button', { name: '系统设置', exact: true }).click();
  const drawer = page.locator('.setting-drawer-container');
  await drawer.getByRole('radio', { name: '跟随系统', exact: true }).locator('..').click();
  await expect(page.locator('body')).toHaveAttribute('arco-theme', 'dark');
  await expect(panel).not.toHaveCSS('background-color', lightBackground);
  await expect(dashboard).toHaveCSS('background-image', 'none');
  await expect(dashboard.locator('.product-tile__image--light')).toBeHidden();
  await expect(dashboard.locator('.product-tile__image--dark')).toBeVisible();

  for (const [label, title] of [
    ['繁體中文（台灣）', '控制台總覽'],
    ['繁體中文（香港）', '控制台總覽'],
    ['English', 'Console overview'],
  ]) {
    await drawer.getByRole('radio', { name: label, exact: true }).locator('..').click();
    await expect(heading).toHaveAccessibleName(title);
    await expectFits(page);
  }
  await expect(dashboard.locator('.dashboard-recent').getByRole('link', { name: 'My instances' })).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(drawer).toBeHidden();
  await page.screenshot({ path: testInfo.outputPath('dashboard-dark-en.png'), fullPage: true });
});
