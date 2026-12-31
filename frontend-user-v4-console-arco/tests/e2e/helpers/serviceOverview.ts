import type { Page, Route } from '@playwright/test';

// 根据接口字段结构构造虚构样本，地址与凭据均为无效示例，不对应真实服务。
export const SERVICE_ID = 910001;

export const BASE_DETAIL = {
  id: SERVICE_ID,
  name: '香港示例云 4核8G300Mbps',
  status: 1,
  billing_cycle: 'monthly',
  billing_cycle_label: '月付',
  product_spec_display: '4核 8G 300Mbps',
  specs: [
    { key: 'os', label: '操作系统', value: 'Debian-12.1-x64' },
    { key: 'area', label: '区域', value: '香港示例数据中心' },
    { key: 'cpu', label: 'CPU', value: '4核' },
    { key: 'memory', label: '内存', value: '8G' },
    { key: 'system_disk_size', label: '系统盘', value: '30G' },
    { key: 'data_disk_size', label: '数据盘', value: '70G' },
    { key: 'bw', label: '带宽', value: '300Mbps峰值' },
    { key: 'ip_num', label: 'IP数量', value: '1个IPv4' },
  ],
  traffic: {
    usage: '577.02',
    limit: 1000,
    remaining: '422.98',
    usage_label: '577.02G',
    limit_label: '1000G',
    remaining_label: '422.98G',
    usage_percent: 57.7,
    limited: true,
    button_text: '购买流量包',
    purchase_enabled: true,
  },
  actions: {
    password_reset: true,
    reinstall: true,
    rescue: true,
    traffic_package: true,
    power: true,
  },
  upstream: { os: '97' },
};

export interface MockHandle {
  /** 改连接信息（端口兜底的正反用例各用一次） */
  setConnection: (patch: Record<string, unknown>) => void;
  /** 记录所有非 GET 的 /services/** 请求，用来断言「没有触发真实操作」 */
  writes: string[];
}

export async function mockClientApi(page: Page): Promise<MockHandle> {
  const writes: string[] = [];
  let connection: Record<string, unknown> = {
    port: 0,
    username: 'root',
    hostname: 'hk-example-910001.example.com',
    dedicated_ip: '203.0.113.10',
    internal_ip: '10.0.0.10',
    password: 'invalid-e2e-example-password',
  };

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'service-overview-e2e-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  // 只读断言：只要出现写请求就说明按钮点下去触发了真实操作
  page.on('request', (request) => {
    if (request.method() === 'GET') return;

    const { pathname } = new URL(request.url());
    if (pathname.startsWith(`/api/v2/client/services/${SERVICE_ID}`)) {
      writes.push(`${request.method()} ${pathname}`);
    }
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return ok({ id: 1000, name: 'e2e用户', nickname: 'e2e用户', email: 'e2e@example.com', cash_balance: '0.00' });
    }

    if (url.pathname.endsWith(`/services/${SERVICE_ID}`) && method === 'GET') {
      return ok({
        service: {
          ...BASE_DETAIL,
          connection: { ...connection },
        },
      });
    }

    if (url.pathname.endsWith(`/services/${SERVICE_ID}/connection`)) {
      // 真实响应是 { connection: {...} }（前端 v2ServiceBaseDetail 从 data.connection 取）
      return ok({ connection: { ...connection } });
    }

    // 重装对话框打开时只读系统列表，顺带证明「打开对话框 ≠ 执行重装」
    if (url.pathname.endsWith(`/services/${SERVICE_ID}/reinstallations/options`)) {
      return ok({
        request_timeout_ms: 60000,
        os: [{ group_name: 'Debian', items: [{ os_id: 12, name: 'Debian 12' }] }],
      });
    }

    return ok({});
  });

  return {
    setConnection: (patch) => {
      connection = { ...connection, ...patch };
    },
    writes,
  };
}
