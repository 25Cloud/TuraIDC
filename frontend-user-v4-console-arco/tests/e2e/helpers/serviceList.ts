import type { Page, Route } from '@playwright/test';

// 所有用户与实例均为虚构数据，IP 使用文档专用地址，不连接真实服务。
export const USER_INFO = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '0.00',
  is_verified: 1,
};

export const CATALOG_TYPES = [
  { label: '云服务器', value: 'vps', icon: 'cloud', count: 2 },
  { label: '游戏云', value: 'dedicated', icon: 'game', count: 1 },
];

export const SERVICES: Record<string, Array<Record<string, unknown>>> = {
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
      upstream: { dedicated_ip: '192.0.2.11', os: 'ubuntu 22.04' },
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
      upstream: { dedicated_ip: '192.0.2.12', os: 'debian 12' },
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
      upstream: { dedicated_ip: '192.0.2.21', os: 'ubuntu 20.04' },
      specs: [],
      remark: '',
    },
  ],
};

export const listRequests: URLSearchParams[] = [];

export async function mockServicesApi(page: Page) {
  listRequests.length = 0;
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
      const keyword = String(url.searchParams.get('keyword') || '')
        .trim()
        .toLowerCase();
      const status = url.searchParams.get('status');
      const statusScope = url.searchParams.get('status_scope');
      const quickFilter = url.searchParams.get('quick_filter');
      const list = source.filter((row) => {
        const upstream = row.upstream as Record<string, unknown> | undefined;
        const matchesKeyword = `${row.name} ${row.id} ${upstream?.dedicated_ip || ''}`.toLowerCase().includes(keyword);
        const matchesStatus =
          statusScope === 'active_pending'
            ? [0, 1].includes(Number(row.status))
            : statusScope === 'active_pending_suspended'
              ? [0, 1, 2].includes(Number(row.status))
              : status === null || String(row.status) === status;
        // 后端续费快捷筛选同时限定已开通实例，不能只按 auto_renew 字段筛选。
        const matchesRenewal =
          quickFilter === 'auto_renew_enabled'
            ? row.status === 1 && row.auto_renew === 1
            : quickFilter === 'auto_renew_disabled'
              ? row.status === 1 && (row.auto_renew === 0 || row.auto_renew == null)
              : true;
        return matchesKeyword && matchesStatus && matchesRenewal;
      });
      return respond({ list, total: list.length, page: 1, page_size: 10 });
    }

    return respond({});
  });
}
