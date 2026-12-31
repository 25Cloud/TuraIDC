import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { listRequests, mockServicesApi, SERVICES } from './helpers/serviceList';
import { BASE_DETAIL, mockClientApi, SERVICE_ID } from './helpers/serviceOverview';

const pageErrors = new WeakMap<Page, string[]>();

test.beforeEach(async ({ page }) => {
  const errors: string[] = [];
  pageErrors.set(page, errors);
  page.on('pageerror', (error) => errors.push(error.message));
});

test.afterEach(async ({ page }) => {
  expect(pageErrors.get(page), '真实业务页面不应出现运行时异常').toEqual([]);
});

async function expectNoPageOverflow(page: Page) {
  const size = await page.evaluate(() => ({
    viewport: document.documentElement.clientWidth,
    document: document.documentElement.scrollWidth,
    body: document.body.scrollWidth,
  }));
  expect(size.document).toBeLessThanOrEqual(size.viewport + 1);
  expect(size.body).toBeLessThanOrEqual(size.viewport + 1);
}

test('真实 Arco 资源页支持组合筛选和清空，结果仅展示匹配实例', async ({ page }) => {
  await mockServicesApi(page);
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  await expect(page.getByRole('heading', { name: '我的实例', exact: true })).toBeVisible();
  await expect(page.locator('.t-button, .t-select, .t-table, .t-dialog')).toHaveCount(0);

  const status = page.getByRole('combobox', { name: '状态分类', exact: true });
  const renewal = page.getByRole('combobox', { name: '续费方式', exact: true });
  const results = page.locator('.service-list-section');
  await expect(page.getByTestId('service-quick-detail')).toHaveCount(0);
  await status.click();
  await expect(status).toHaveAttribute('aria-expanded', 'true');
  await page.getByRole('option', { name: '已暂停', exact: true }).click();
  await expect(results).toContainText('NAT 游戏云 EGS');
  await expect(results).not.toContainText('香港云服务器 2C4G');
  await expect.poll(() => listRequests.at(-1)?.get('status')).toBe('2');

  await renewal.click();
  await page.getByRole('option', { name: '自动续费', exact: true }).click();
  await expect(page.getByText('没有符合筛选条件的实例', { exact: true })).toBeVisible();
  await expect(page.locator('.service-row-card')).toHaveCount(0);
  await expect(results.locator('.service-row-actions')).toHaveCount(0);
  await expect.poll(() => listRequests.at(-1)?.get('quick_filter')).toBe('auto_renew_enabled');
  await expect.poll(() => listRequests.at(-1)?.get('status')).toBe('2');

  // Arco 的清空控件没有独立访问名称，限定当前组合框内的真实清空图标。
  await status.hover();
  await status.locator('.arco-select-view-clear-btn').click();
  await expect(page.locator('.service-row-card')).toHaveCount(1);
  await expect(results).toContainText('香港云服务器 2C4G');
  await expect.poll(() => listRequests.at(-1)?.get('status')).toBeNull();
  await expect.poll(() => listRequests.at(-1)?.get('quick_filter')).toBe('auto_renew_enabled');
  await renewal.hover();
  await renewal.locator('.arco-select-view-clear-btn').click();
  await expect(page.locator('.service-row-card')).toHaveCount(3);
  await expect.poll(() => listRequests.at(-1)?.get('quick_filter')).toBeNull();
  await expect.poll(() => listRequests.at(-1)?.get('status')).toBeNull();

  const search = page.locator('.service-filter-bar__search').getByRole('textbox');
  await search.fill('192.0.2.12');
  await search.press('Enter');
  await expect(results).toContainText('上海云服务器 4C8G');
  await expect(results).toContainText('192.0.2.12');
  await search.fill('没有匹配的实例');
  await search.press('Enter');
  await expect(page.getByText('没有符合筛选条件的实例', { exact: true })).toBeVisible();
  await expect(results.locator('.service-row-actions')).toHaveCount(0);
  await expect(page.locator('.service-row-card')).toHaveCount(0);
  await search.fill('');
  await search.press('Enter');
  await expect(page.locator('.service-row-card')).toHaveCount(3);
  await expect(results).toContainText('香港云服务器 2C4G');
  await expectNoPageOverflow(page);
});

test('完整详情中的复杂动作打开与取消均不下发写请求', async ({ page }) => {
  const mock = await mockClientApi(page);
  await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });
  await page.locator('.os-cell').getByRole('button', { name: '重装系统', exact: true }).click();
  const reinstall = page.getByRole('dialog', { name: '重装系统', exact: true });
  await expect(reinstall).toBeVisible();
  await reinstall.getByRole('button', { name: '取消', exact: true }).click();
  await expect(reinstall).toBeHidden();
  await page.locator('.credential-password-value').getByRole('button', { name: '重置密码', exact: true }).click();
  const password = page.getByRole('dialog', { name: '重置实例密码', exact: true });
  await expect(password).toBeVisible();
  await password.getByRole('button', { name: '取消', exact: true }).click();
  await expect(password).toBeHidden();
  expect(mock.writes).toEqual([]);
  await expectNoPageOverflow(page);
});

test('键盘可筛选、取消备注、从卡片名称进入实例，窄屏保持完整入口', async ({ page }, testInfo) => {
  await mockServicesApi(page);
  const writes: string[] = [];
  page.on('request', (request) => {
    if (!['GET', 'HEAD', 'OPTIONS'].includes(request.method()) && /\/api\/v2\/client\/services\//.test(request.url())) {
      writes.push(request.method());
    }
  });
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  if (testInfo.project.name === 'mobile') {
    const viewport = page.viewportSize()!;
    const header = page.locator('.console-header-bar');
    await expect.poll(async () => (await header.boundingBox())?.x).toBe(0);
    const settings = page.getByRole('button', { name: '系统设置', exact: true });
    for (const operation of [settings, page.locator('.header-user-btn')]) {
      const box = await operation.boundingBox();
      expect(box!.x + box!.width, '窄屏顶栏操作应完整位于可见视口').toBeLessThanOrEqual(viewport.width + 1);
    }
    await settings.click();
    const settingsDrawer = page.locator('.setting-drawer-container');
    await expect(settingsDrawer).toBeVisible();
    await settingsDrawer.locator('.arco-drawer-close-btn').click();
    await expect(settingsDrawer).toBeHidden();
    await page.getByRole('button', { name: '打开菜单', exact: true }).click();
    const navigation = page.getByRole('dialog', { name: '应用导航' });
    await expect(navigation).toBeVisible();
    await navigation.getByRole('button', { name: '关闭菜单', exact: true }).click();
    await expect(navigation).toBeHidden();
  }
  const search = page.locator('.service-filter-bar__search').getByRole('textbox');
  await search.fill('上海云服务器');
  await search.press('Enter');
  await expect(page.locator('.service-row-card')).toHaveCount(1);
  const instance = page
    .locator('.service-list-section')
    .getByRole('button', { name: '上海云服务器 4C8G', exact: true });
  const card = page.locator('.service-row-card');
  await expect(page.getByTestId('service-quick-detail')).toHaveCount(0);
  await expect(card.getByRole('button', { name: '上海云服务器 4C8G 控制台', exact: true })).toBeVisible();
  const cardBox = await page.locator('.service-row-card').boundingBox();
  const gridBox = await page.locator('.service-card-grid').boundingBox();
  expect(Math.abs(cardBox!.width - gridBox!.width), '只剩一个实例时应填满列表宽度').toBeLessThanOrEqual(1);

  const edit = card.getByRole('button', { name: '添加备注', exact: true });
  await edit.focus();
  await edit.press('Enter');
  const dialog = page.getByRole('dialog', { name: /备注/ });
  await expect(dialog).toBeVisible();
  await dialog.getByRole('textbox').fill('取消时不得保存的测试备注');
  const cancel = dialog.getByRole('button', { name: '取消', exact: true });
  await cancel.focus();
  await page.keyboard.press('Enter');
  await expect(dialog).toBeHidden();
  await expect(card).not.toContainText('取消时不得保存的测试备注');
  expect(writes).toEqual([]);
  await expectNoPageOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('实例单卡铺满.png'), fullPage: true });
  await instance.press('Space');
  await expect(page).toHaveURL(/\/client\/services\/102$/);
});

test('通栏与实例工具栏在桌面和手机保持可用，能进入同一实例的详情页签', async ({ page, isMobile }, testInfo) => {
  await mockServicesApi(page);
  await page.route('**/api/v2/site/config', (route) =>
    route.fulfill({
      json: { code: 0, data: { site_name: '示例云', brand_radius: '24' } },
    }),
  );
  await page.route('**/api/v2/client/services/101', (route) =>
    route.fulfill({
      json: { code: 0, data: { service: { ...BASE_DETAIL, id: 101, name: '香港云服务器 2C4G' } } },
    }),
  );
  await page.route('**/api/v2/client/services/101/console/capabilities', (route) =>
    route.fulfill({
      json: { code: 0, data: { supported: true, areas: [] } },
    }),
  );

  const widths = isMobile ? [390] : [1440, 1224];
  await page.goto('/client/services?catalog_type=vps', { waitUntil: 'domcontentloaded' });
  const brand = page.locator('.header-logo-container');
  const top = page.locator('.console-header-bar');
  const heading = page.locator('.client-services .client-page-heading');
  const title = heading.getByRole('heading', { level: 1, name: '我的实例', exact: true });
  const toolbar = page.locator('.service-toolbar');
  const buy = page.getByRole('button', { name: '去选购商品', exact: true });
  const refresh = toolbar.getByRole('button', { name: '刷新', exact: true });
  const views = page.getByRole('group', { name: '实例显示方式' });
  const card = page.locator('.service-row-card').filter({ hasText: '香港云服务器 2C4G' });
  const searchControl = page.locator('.service-filter-bar__search');
  const search = searchControl.getByRole('textbox');
  const layout = page.locator('.turaidc-console-arco-layout');

  await expect(brand).toHaveAttribute('aria-label', '示例云');
  await expect(buy).toHaveCSS('border-radius', '0px');
  for (const width of widths) {
    await page.setViewportSize({ width, height: isMobile ? 844 : 900 });
    await expect(top).toHaveJSProperty('offsetHeight', 50);
    const topBox = (await top.boundingBox())!;
    expect(topBox.x).toBe(0);
    expect(topBox.width).toBe(width);
    await expect(card).toHaveCSS('border-radius', '0px');
    await expectNoPageOverflow(page);

    if (isMobile) {
      await expect(views).toHaveCount(0);
      const status = page.getByRole('combobox', { name: '状态分类', exact: true });
      const submit = searchControl
        .locator('.service-filter-bar__submit')
        .and(searchControl.getByRole('button', { name: '搜索实例', exact: true }));
      for (const control of [buy, refresh, status, searchControl, submit, card.locator('.service-name-button')]) {
        await expect.poll(async () => (await control.boundingBox())?.height ?? 0).toBeGreaterThanOrEqual(44);
      }
      for (const control of [refresh, submit]) {
        await expect.poll(async () => (await control.boundingBox())?.width ?? 0).toBeGreaterThanOrEqual(44);
      }
      const filterBarWidth = (await page.locator('.service-filter-bar').boundingBox())!.width;
      expect((await status.boundingBox())?.width).toBe(filterBarWidth);
      expect((await searchControl.boundingBox())?.width).toBe(filterBarWidth);
      await search.fill('192.0.2.11');
      await submit.click();
      await expect.poll(() => listRequests.at(-1)?.get('keyword')).toBe('192.0.2.11');
      await expect(page.locator('.service-row-card')).toHaveCount(1);
      await expect(card).toBeVisible();
      await expectNoPageOverflow(page);

      const toggle = top
        .getByRole('button', { name: '打开菜单', exact: true })
        .or(top.getByRole('button', { name: '关闭菜单', exact: true }));
      await expect(toggle).toHaveAccessibleName('打开菜单');
      await toggle.click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'true');
      await expect(toggle).toHaveAccessibleName('关闭菜单');
      const navigation = page.locator('.console-navigation');
      await expect(navigation).not.toHaveAttribute('inert');
      await navigation.getByRole('button', { name: '关闭菜单', exact: true }).click();
      await expect(toggle).toHaveAttribute('aria-expanded', 'false');
      await expect(navigation).toHaveAttribute('inert');
      await expect(navigation).toBeHidden();
    } else {
      const nav = page.locator('#console-navigation');
      await expect(nav).toHaveJSProperty('offsetWidth', 200);
      const navBox = (await nav.boundingBox())!;
      expect(navBox.y).toBe(50);
      await expect(heading).toHaveJSProperty('offsetHeight', 51);
      await expect(title).toHaveCSS('font-size', '16px');
      await expect(title).toHaveCSS('font-weight', '700');
      const buyControl = buy.and(toolbar.locator('.service-buy-button'));
      await expect(buyControl).toHaveJSProperty('offsetHeight', 30);
      await expect(buyControl).toHaveCSS('font-size', '12px');
      await expect(refresh).toHaveJSProperty('offsetHeight', 30);
      await expect(refresh).toHaveJSProperty('offsetWidth', 30);
      await expect(page.locator('.service-filter-bar__catalog')).toBeHidden();
      await expect(toolbar).toHaveJSProperty('offsetHeight', 30);
      await expect(searchControl).toHaveJSProperty('offsetHeight', 30);
      await expect(views).toHaveJSProperty('offsetWidth', 94);
      await expect(views).toHaveJSProperty('offsetHeight', 28);
      const groups = page.locator('.service-group-tabs');
      const activeGroup = groups.getByRole('button', { name: /云服务器/ });
      await expect(activeGroup).toHaveAttribute('aria-current', 'true');
      await expect(activeGroup).toHaveJSProperty('offsetHeight', 45);
      await expect(activeGroup).toHaveCSS('background-color', 'rgb(255, 255, 255)');
      const toolbarBox = (await toolbar.boundingBox())!;
      const groupsBox = (await groups.boundingBox())!;
      const navRight = navBox.x + navBox.width;
      expect(Math.abs((await title.boundingBox())!.x - navRight - 20)).toBeLessThanOrEqual(1);
      expect(Math.abs(toolbarBox.x - navRight - 20)).toBeLessThanOrEqual(1);
      expect(groupsBox.y).toBeGreaterThanOrEqual(toolbarBox.y + toolbarBox.height - 1);
      const buyBox = (await buy.boundingBox())!;
      const searchBox = (await search.boundingBox())!;
      const refreshBox = (await refresh.boundingBox())!;
      expect(buyBox.x).toBeLessThan(searchBox.x);
      expect(refreshBox.x).toBeGreaterThan(searchBox.x + searchBox.width - 1);
      expect(Math.abs(buyBox.y - refreshBox.y)).toBeLessThanOrEqual(2);
    }
    await page.screenshot({ path: testInfo.outputPath(`实例列表-${width}.png`) });
  }

  const requestsBeforeRefresh = listRequests.length;
  await refresh.click();
  await expect.poll(() => listRequests.length).toBe(requestsBeforeRefresh + 1);
  await expect.poll(() => listRequests.at(-1)?.get('catalog_type')).toBe('vps');

  if (!isMobile) {
    await views.getByRole('button', { name: '列表', exact: true }).click();
    await expect(views.getByRole('button', { name: '列表', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('.service-table-card')).toBeVisible();
    await expect(page.getByTestId('service-quick-detail')).toHaveCount(0);
    await expect(page.locator('.service-table-card')).toContainText('香港云服务器 2C4G');
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(card).toBeVisible();
    await expect(views).toHaveCount(0);
    await page.setViewportSize({ width: 1224, height: 900 });
    await expect(views.getByRole('button', { name: '列表', exact: true })).toHaveAttribute('aria-pressed', 'true');
    await views.getByRole('button', { name: '卡片', exact: true }).click();
  }

  await card.getByRole('button', { name: '香港云服务器 2C4G 控制台' }).click();
  await expect(page).toHaveURL(/\/client\/services\/101$/);
  await expect(page.getByRole('heading', { name: '香港云服务器 2C4G', exact: true })).toBeVisible();
  const tabs = page.getByRole('tablist', { name: '实例功能' });
  const firstTab = tabs.getByRole('tab').first();
  const nextTab = tabs.getByRole('tab').nth(1);
  await expect(firstTab).toHaveAttribute('aria-selected', 'true');
  await expect(nextTab).toHaveAttribute('aria-selected', 'false');
  const firstBox = (await firstTab.boundingBox())!;
  const nextBox = (await nextTab.boundingBox())!;
  expect(firstBox.y).toBe(nextBox.y);
  expect(firstBox.x).toBeLessThan(nextBox.x);
  await firstTab.focus();
  await page.keyboard.press('ArrowRight');
  await expect(nextTab).toHaveAttribute('aria-selected', 'true');
  await expect(nextTab).toBeFocused();
  await page.keyboard.press('Home');
  await expect(firstTab).toHaveAttribute('aria-selected', 'true');
  await expect(layout.locator('[role="tabpanel"]')).toHaveAttribute('aria-labelledby', 'instance-tab-overview');
  await expectNoPageOverflow(page);
  for (const width of widths) {
    await page.setViewportSize({ width, height: isMobile ? 844 : 900 });
    await expectNoPageOverflow(page);
    await page.screenshot({ path: testInfo.outputPath(`实例详情-${width}.png`) });
  }
  await page.locator('.service-console').getByRole('button', { name: '我的实例', exact: true }).click();
  await expect(page).toHaveURL(/\/client\/services\?catalog_type=vps$/);
  await expect(card).toBeVisible();
  await page.route('http://127.0.0.1:5175/products', (route) => route.fulfill({ body: '示例商品目录' }));
  await buy.click();
  await expect(page).toHaveURL('http://127.0.0.1:5175/products');
});

test('卡片与表格铺满工作区，列表偏好不影响手机，点击名称进入实例', async ({ page, isMobile }, testInfo) => {
  await page.setViewportSize(isMobile ? { width: 320, height: 720 } : { width: 1224, height: 900 });
  if (isMobile) {
    await page.addInitScript(() => localStorage.setItem('client-services-view-mode', 'list'));
  }
  await mockServicesApi(page);
  await page.goto('/client/services?catalog_type=vps', { waitUntil: 'domcontentloaded' });

  const views = page.locator('.service-view-switch');
  const cardsView = views.getByRole('button', { name: '卡片', exact: true });
  const tableView = views.getByRole('button', { name: '列表', exact: true });
  const cards = page.locator('.service-card-grid');
  const shanghai = '上海云服务器 4C8G';
  const hongKong = '香港云服务器 2C4G';
  const card = cards.locator('.service-row-card').filter({
    has: page.getByRole('button', { name: shanghai, exact: true }),
  });
  const name = card.locator('.service-name-button');
  await expect(name).toBeVisible();
  await expect(page.getByTestId('service-quick-detail')).toHaveCount(0);
  const toolbar = page.locator('.service-toolbar');
  if (isMobile) {
    await expect(views).toHaveCount(0);
    await expect(page.locator('.service-table-card')).toHaveCount(0);
    expect((await card.boundingBox())!.width).toBe((await toolbar.boundingBox())!.width);
    await expectNoPageOverflow(page);
    await name.click();
    await expect(page).toHaveURL(/\/client\/services\/102$/);
    return;
  }
  await expect(cardsView).toHaveText('卡片');
  await expect(tableView).toHaveText('列表');
  await expect(cardsView).toHaveAttribute('aria-pressed', 'true');
  await expect(name).toHaveCSS('font-size', '15px');
  await expect(name).toHaveCSS('font-weight', '600');
  await expect(card.locator('.service-system-icon')).toHaveJSProperty('offsetWidth', 32);
  await expect(card.locator('.service-system-icon')).toHaveJSProperty('offsetHeight', 32);
  const state = card.locator('.service-state');
  await expect(state).toHaveText('已开通');
  await expect
    .poll(
      () =>
        state.evaluate((element) => {
          const ring = getComputedStyle(element, '::before');
          return ring.content !== 'none' && (Number.parseFloat(ring.borderTopWidth) > 0 || ring.boxShadow !== 'none');
        }),
      '卡片状态应显示色环',
    )
    .toBe(true);

  const fullWidth = (await toolbar.boundingBox())!.width;
  const cardWidth = (await card.boundingBox())!.width;
  expect(Math.abs(2 * cardWidth + 20 - fullWidth)).toBeLessThanOrEqual(1);
  await tableView.press('Enter');
  await expect(tableView).toHaveAttribute('aria-pressed', 'true');

  const table = page.locator('.service-table-card');
  const tableRow = (instanceName: string) =>
    table.getByRole('row').filter({
      has: page.getByRole('button', { name: instanceName, exact: true }),
    });
  await expect(table.getByRole('columnheader', { name: '状态', exact: true })).toHaveCSS('font-size', '12px');
  await expect(tableRow(shanghai).locator('.service-state')).toHaveText('已开通');
  await expect(page.getByTestId('service-quick-detail')).toHaveCount(0);
  expect((await table.boundingBox())!.width).toBe(fullWidth);
  await page.screenshot({ path: testInfo.outputPath('实例表格铺满.png') });
  await page.setViewportSize({ width: 900, height: 800 });
  await expect
    .poll(
      () =>
        table.evaluate((element) => {
          const scroller = [element, ...Array.from(element.querySelectorAll('div'))].find(
            (candidate) =>
              /^(?:auto|scroll)$/.test(getComputedStyle(candidate).overflowX) &&
              candidate.scrollWidth > candidate.clientWidth,
          );
          if (!scroller) return 0;
          scroller.scrollLeft = scroller.scrollWidth;
          return scroller.scrollLeft;
        }),
      '横向溢出应由表格容器实际滚动',
    )
    .toBeGreaterThan(0);
  await expectNoPageOverflow(page);

  await page.setViewportSize({ width: 1224, height: 900 });
  await cardsView.click();
  await expect(cards.getByRole('button', { name: hongKong, exact: true })).toBeVisible();
  await tableView.click();
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(tableView).toHaveAttribute('aria-pressed', 'true');
  await expect(tableRow(hongKong)).toBeVisible();

  await page.getByRole('button', { name: '系统设置', exact: true }).click();
  const drawer = page.locator('.setting-drawer-container');
  await drawer.locator('.arco-form-item').filter({ hasText: '展示多标签Tab页' }).getByRole('switch').click();
  await drawer
    .locator('.setting-mode-option')
    .filter({ hasText: /^深色$/ })
    .click();
  await expect(page.locator('body')).toHaveAttribute('arco-theme', 'dark');
  await drawer.locator('.arco-drawer-close-btn').click();
  await expect(page.locator('.service-group-tabs [aria-current="true"]')).not.toHaveCSS(
    'background-color',
    'rgb(255, 255, 255)',
  );
  await page.setViewportSize({ width: 1224, height: 440 });
  const tabs = page.locator('.turaidc-console-arco-layout-tabs-nav');
  await expect(tabs).toBeVisible();
  const tabsBox = (await tabs.boundingBox())!;
  expect((await page.locator('.client-services .client-page-heading').boundingBox())!.y).toBeGreaterThanOrEqual(
    tabsBox.y + tabsBox.height,
  );
  await expect(tableRow(hongKong).locator('.service-state')).toBeVisible();
  await tableRow(hongKong).getByRole('button', { name: hongKong, exact: true }).click();
  await expect(page).toHaveURL(/\/client\/services\/101$/);
});

test('多种实例共用全宽列表，试用机隐藏续费，虚拟主机和 CDN 保留各自字段', async ({ page, isMobile }, testInfo) => {
  await mockServicesApi(page);
  const list = [
    { ...SERVICES.vps[0], invoice: { id: 21 }, status_tone: 'success' },
    {
      id: 302,
      name: '网站空间',
      status: 1,
      console_template: 'web_hosting',
      domain: 'host.example.org',
      billing_cycle: 'ontrial',
      specs: [{ label: '数据库空间', value: '512 MB' }],
    },
    {
      id: 303,
      name: '静态资源加速',
      status: 1,
      console_template: 'cdn',
      billing_cycle: 'monthly',
      specs: [
        { label: '节点区域', value: '华东' },
        { label: '流量', value: '200 GB' },
      ],
    },
    ...SERVICES.dedicated,
  ];
  await page.route(/\/api\/v2\/client\/services(?:\?|$)/, (route) =>
    route.fulfill({ json: { code: 0, data: { list, total: list.length } } }),
  );
  if (!isMobile) await page.setViewportSize({ width: 1912, height: 956 });
  await page.goto('/client/services');
  const cards = page.locator('.service-row-card');
  await expect(cards).toHaveCount(list.length);
  await expect(cards.first().getByRole('button', { name: /更多操作/ })).toBeVisible();
  await expect(cards.nth(1)).toContainText('512 MB');
  await expect(cards.nth(1).getByRole('button', { name: 'host.example.org' })).toBeVisible();
  await expect(cards.nth(1).getByRole('button', { name: '立即续费' })).toHaveCount(0);
  await expect(cards.nth(2)).toContainText('华东');
  await expect(cards.nth(2)).toContainText('200 GB');
  await expect(cards.nth(2)).toContainText('月付');
  await expect(cards.nth(2)).not.toContainText('试用机');
  await expect(cards.nth(2)).not.toContainText('CPU');
  await expectNoPageOverflow(page);
  await page.screenshot({ path: testInfo.outputPath('多种实例全宽布局.png') });
  if (isMobile) return;

  const first = (await cards.first().boundingBox())!;
  const third = (await cards.nth(2).boundingBox())!;
  expect(third.y).toBe(first.y);
  expect((await cards.nth(3).boundingBox())!.y).toBeGreaterThan(first.y);
  expect(
    Math.abs(third.x + third.width - first.x - (await page.locator('.service-toolbar').boundingBox())!.width),
  ).toBeLessThan(1);
  await page.locator('.service-view-switch').getByRole('button', { name: '列表' }).click();
  const table = page.locator('.service-table-card');
  const hosting = table.getByRole('row').filter({ hasText: '网站空间' });
  await expect(hosting).toContainText('512 MB');
  await expect(hosting.getByRole('button', { name: '立即续费' })).toHaveCount(0);
  await expect(table.getByRole('row').filter({ hasText: '静态资源加速' })).toContainText('200 GB');
  await expect(table.getByRole('row').filter({ hasText: '静态资源加速' })).toContainText('月付');
});
