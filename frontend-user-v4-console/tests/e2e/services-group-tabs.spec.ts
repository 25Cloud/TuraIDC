import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 控制台「服务实例」按一级分组切分。
 *
 * 背景：实例列表此前只有一个不起眼的「服务分类」下拉，一级分组（云服务器 / 游戏云 /
 * 虚拟主机……）混在一起看不出自己有哪些产品。现在桌面端顶部是一条一级分组 tab，
 * 第一项是「全部产品」，每项带该分组的实例数；窄屏仍用同源的下拉（改的是同一个
 * filters.catalog_type）。切换后地址要带上 catalog_type，刷新与分享停在同一分组。
 */

const USER_INFO = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '0.00',
  is_verified: 1,
};

const CATALOG_TYPES = [
  { label: '云服务器', value: 'vps', icon: 'cloud', count: 2 },
  { label: '游戏云', value: 'dedicated', icon: 'game', count: 1 },
];

const SERVICES: Record<string, Array<Record<string, unknown>>> = {
  vps: [
    {
      id: 101,
      name: '香港云服务器 2C4G',
      custom_service_name: '',
      status: 1,
      billing_cycle: 'monthly',
      expires_at: '2027-01-01 00:00:00',
      auto_renew: 1,
      product: { type_label: '云服务器', group_name: '香港', console_template: 'default' },
      upstream: { dedicated_ip: '1.1.1.1', os: 'ubuntu 22.04' },
      specs: [],
      remark: '',
    },
    {
      id: 102,
      name: '上海云服务器 4C8G',
      custom_service_name: '',
      status: 1,
      billing_cycle: 'monthly',
      expires_at: '2027-02-01 00:00:00',
      auto_renew: 0,
      product: { type_label: '云服务器', group_name: '上海', console_template: 'default' },
      upstream: { dedicated_ip: '1.1.1.2', os: 'debian 12' },
      specs: [],
      remark: '',
    },
  ],
  dedicated: [
    {
      id: 201,
      name: 'NAT 游戏云 EGS',
      custom_service_name: '',
      status: 2,
      billing_cycle: 'monthly',
      expires_at: '2027-03-01 00:00:00',
      auto_renew: 0,
      product: { type_label: '游戏云', group_name: 'NAT 游戏云', console_template: 'default' },
      upstream: { dedicated_ip: '2.2.2.2', os: 'ubuntu 20.04' },
      specs: [],
      remark: '',
    },
  ],
};

async function mockServicesApi(page: Page, total?: number, options: { filter?: boolean } = {}) {
  const listRequests: URLSearchParams[] = [];
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'services-group-tabs-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER_INFO);
    }

    if (url.pathname.endsWith('/services/grouped-overview')) {
      return respond({
        total: 3,
        category_total: 2,
        list: [],
        catalog_types: CATALOG_TYPES,
      });
    }

    if (url.pathname.endsWith('/services')) {
      listRequests.push(url.searchParams);
      const catalogType = url.searchParams.get('catalog_type') || '';
      const source = catalogType
        ? SERVICES[catalogType] || []
        : [...(SERVICES.vps || []), ...(SERVICES.dedicated || [])];
      const status = url.searchParams.get('status');
      const statusScope = url.searchParams.get('status_scope');
      const quickFilter = url.searchParams.get('quick_filter');
      const list = options.filter
        ? source.filter((row) => {
            const matchesStatus =
              statusScope === 'active_pending_suspended'
                ? [0, 1, 2].includes(Number(row.status))
                : status === null || String(row.status) === status;
            // 后端续费快捷筛选同时限定已开通实例，不能只按 auto_renew 字段筛选。
            const matchesRenewal =
              quickFilter === 'auto_renew_enabled'
                ? row.status === 1 && row.auto_renew === 1
                : quickFilter === 'auto_renew_disabled'
                  ? row.status === 1 && (row.auto_renew === 0 || row.auto_renew == null)
                  : true;
            return matchesStatus && matchesRenewal;
          })
        : source;
      const current = Number(url.searchParams.get('page') || 1);
      const pageSize = Number(url.searchParams.get('page_size') || 10);
      const rows = total ? [{ ...list[0], name: `第 ${current} 页，每页 ${pageSize} 条` }] : list;
      return respond({ list: rows, total: total ?? rows.length, page: current, page_size: pageSize });
    }

    return respond({});
  });
  return listRequests;
}

test('用户服务列表仅将明确删除的状态码 4 显示为已删除', async ({ page }) => {
  await mockServicesApi(page);
  const list = [
    { ...SERVICES.vps[0], status: 4, status_label: '已删除' },
    { ...SERVICES.vps[1], status: 4, status_label: '已取消' },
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
    const listRequests = await mockServicesApi(page);
    await page.goto('/client/services');

    const tabs = page.locator('.service-group-tabs');
    await expect(tabs).toBeVisible();

    // 第一个是「全部商品」（client.services.allProducts），后面按一级分组排，每项带数量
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
    await expect.poll(() => listRequests.at(-1)?.get('catalog_type')).toBe('vps');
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

  for (const path of ['/client/services', '/client/products/services']) {
    test(`${path} 带 catalog_type 时选中对应分组并加载实例`, async ({ page }) => {
      await mockServicesApi(page);
      await page.goto(`${path}?catalog_type=dedicated`);

      const tabItems = page.locator('.service-group-tabs .service-group-tab');
      await expect(tabItems.nth(2)).toHaveClass(/is-active/);
      await expect(page.locator('.service-row-card')).toHaveCount(1);
      await expect(page.locator('.service-row-card')).toContainText('NAT 游戏云 EGS');
    });
  }

  for (const path of ['/client/catalog', '/client/products/catalog']) {
    test(`${path} 跳转到官网选购页`, async ({ page }) => {
      await mockServicesApi(page);
      await page.route('**/products', (route) =>
        route.fulfill({ contentType: 'text/html; charset=utf-8', body: '官网选购页' }),
      );
      await page.goto(path, { waitUntil: 'domcontentloaded' });
      await expect(page).toHaveURL((url) => url.pathname === '/products');
      await expect(page.getByText('官网选购页')).toBeVisible();
    });
  }

  test('修改每页条数只请求一次并回到第一页', async ({ page }) => {
    const listRequests = await mockServicesApi(page, 43);
    await page.goto('/client/services');
    const pagination = page.locator('.service-pagination');
    await pagination.getByText('2', { exact: true }).click();
    const card = page.locator('.service-row-card');
    await expect(card).toContainText('第 2 页，每页 10 条');
    const before = listRequests.length;
    await pagination.locator('.t-select').click();
    await page.locator('.t-select-option:visible', { hasText: '20' }).click();
    await expect(card).toContainText('第 1 页，每页 20 条');
    expect(listRequests.at(-1)?.get('page_size')).toBe('20');
    expect(listRequests.at(-1)?.get('page')).toBe('1');
    expect(listRequests).toHaveLength(before + 1);
  });

  test('状态与续费方式组合筛选同时下发 status 与 quick_filter', async ({ page }) => {
    const listRequests = await mockServicesApi(page, undefined, { filter: true });
    await page.goto('/client/services');
    await expect(page.locator('.service-row-card')).toHaveCount(3);

    const statusSelect = page.locator('.service-filter-bar .t-select').nth(1);
    const renewSelect = page.locator('.service-filter-bar .t-select').nth(2);
    await statusSelect.click();
    await page
      .locator('.t-select-option:visible')
      .filter({ hasText: /^已暂停$/ })
      .click();
    await expect.poll(() => listRequests.at(-1)?.get('status')).toBe('2');
    await expect.poll(() => listRequests.at(-1)?.get('status_scope')).toBeNull();
    await expect(page.locator('.service-row-card')).toHaveCount(1);
    await expect(page.locator('.service-row-card')).toContainText('NAT 游戏云 EGS');

    // 选择「自动续费」后仍必须把已选的状态一起发给后端，不能只发 quick_filter。
    await renewSelect.click();
    await page
      .locator('.t-select-option:visible')
      .filter({ hasText: /^自动续费$/ })
      .click();
    await expect.poll(() => listRequests.at(-1)?.get('quick_filter')).toBe('auto_renew_enabled');
    await expect.poll(() => listRequests.at(-1)?.get('status')).toBe('2');
    await expect.poll(() => listRequests.at(-1)?.get('status_scope')).toBeNull();
    // 后端续费快捷筛选只命中已开通实例，已暂停与自动续费的交集为空。
    await expect(page.locator('.service-row-card')).toHaveCount(0);

    // 切换分组时，状态与续费条件同样不能被丢掉。
    await page.locator('.service-group-tabs .service-group-tab').nth(1).click();
    await expect.poll(() => listRequests.at(-1)?.get('catalog_type')).toBe('vps');
    expect(listRequests.at(-1)?.get('status')).toBe('2');
    expect(listRequests.at(-1)?.get('quick_filter')).toBe('auto_renew_enabled');

    await renewSelect.click();
    await page
      .locator('.t-select-option:visible')
      .filter({ hasText: /^未开启自动续费$/ })
      .click();
    await expect.poll(() => listRequests.at(-1)?.get('quick_filter')).toBe('auto_renew_disabled');
    await expect.poll(() => listRequests.at(-1)?.get('status')).toBe('2');
  });

  test('窄屏切换分组只请求一次，刷新保留选择，回到全部后清除分组参数', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    const listRequests = await mockServicesApi(page);
    await page.goto('/client/products/services?catalog_type=dedicated&quick_filter=auto_renew_enabled');

    const select = page.locator('.service-filter-bar__catalog');
    const cards = page.locator('.service-row-card');
    await expect(page.locator('.service-group-tabs')).toBeHidden();
    await expect(select).toBeVisible();
    await expect(cards).toHaveCount(1);
    const before = listRequests.length;
    await select.click();
    await page.locator('.t-select-option:visible', { hasText: '云服务器' }).click();
    await expect(cards).toHaveCount(2);
    expect(listRequests).toHaveLength(before + 1);
    expect(listRequests[before].get('catalog_type')).toBe('vps');
    await expect(page).toHaveURL((url) => url.searchParams.get('catalog_type') === 'vps');
    await page.reload();
    await expect(cards).toHaveCount(2);
    await select.click();
    await page.locator('.t-select-option:visible', { hasText: '全部商品' }).click();
    await expect(cards).toHaveCount(3);
    await expect(page).toHaveURL(
      (url) => !url.searchParams.has('catalog_type') && url.searchParams.get('quick_filter') === 'auto_renew_enabled',
    );
  });
});
