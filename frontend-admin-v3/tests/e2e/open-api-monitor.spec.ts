import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 管理端「开放接口 → API 监控」标签回归。
 *
 * 覆盖：
 *  1) 仅持有 open_api.view 的管理员也能看到并使用监控标签；manage 隐含 view；
 *  2) 无 open_api.view 时监控标签不渲染；
 *  3) 全站指标、用户排行（含 user_id）与最近失败展示；
 *  4) days / status / key_id / user_id 组合筛选和重置，非法 ID 不发请求并提示；
 *  5) 监控接口 403 时显示友好权限提示，重试可在恢复后加载；
 *  6) 请求头禁用缓存，查询参数不带多余字段。
 */

const CONFIG = {
  enabled: 1,
  require_phone: 0,
  require_verified: 0,
  max_keys_per_user: 10,
  rate_limit: 60,
  write_rate_limit: 30,
  usage_log_retention_days: 90,
};

function makeAdminReport(): Record<string, any> {
  return {
    summary: {
      calls: 1000,
      success: 950,
      failures: 50,
      success_rate: 95,
      avg_ms: 120,
      p95: 480,
      sample: 400,
      limited: 12,
      server_errors: 8,
      unassigned: 3,
    },
    trend: [
      {
        label: '10:00',
        bucket: '2026-12-30 10:00',
        calls: 600,
        failures: 20,
        limited: 5,
        server_errors: 3,
        unassigned: 1,
        elapsed: 60000,
        avg_ms: 100,
        success_rate: 96.67,
      },
      {
        label: '11:00',
        bucket: '2026-12-30 11:00',
        calls: 400,
        failures: 30,
        limited: 7,
        server_errors: 5,
        unassigned: 2,
        elapsed: 60000,
        avg_ms: 150,
        success_rate: 92.5,
      },
    ],
    codes: [{ status: 429, business: 42900, calls: 12 }],
    recent: [
      {
        id: 9101,
        key_id: 12,
        user_id: 77,
        time: '2026-12-30 11:05:00',
        method: 'POST',
        path: '/v2/orders',
        status: 429,
        business: 42900,
        request_id: 'req-admin-1',
        ms: 45,
      },
    ],
    slow: [
      {
        id: 9102,
        key_id: 12,
        user_id: 77,
        time: '2026-12-30 11:06:00',
        method: 'GET',
        path: '/v2/services/101',
        status: 200,
        business: 0,
        request_id: 'req-admin-slow-1',
        ms: 980,
      },
    ],
    keys: [{ id: 12, calls: 800, failures: 30, name: '生产密钥', key_prefix: 'tura_prod' }],
    users: [{ id: 77, calls: 600, failures: 20 }],
    routes: [{ route: 'GET /v2/services/{id}', calls: 500, failures: 25, elapsed: 90000, avg_ms: 180 }],
    failed_routes: [{ route: 'GET /v2/services/{id}', calls: 500, failures: 25, elapsed: 90000, avg_ms: 180 }],
    alerts: [{ id: 7001, key_id: 12, event: 'server', time: '2026-12-30 11:04:00' }],
    limit: { time: '2026-12-30 11:20:00', quiet: false },
    days: 1,
    bucket: 'hour',
    from: '2026-12-30',
    as_of: '2026-12-30 11:30:00',
    timezone: 'Asia/Shanghai',
    sample_limit: 2000,
  };
}

interface MonitorRequest {
  params: URLSearchParams;
  headers: Record<string, string>;
}

type MonitorResponder = (context: { route: Route; params: URLSearchParams; index: number }) => Promise<void> | void;

async function mockAdminApi(
  page: Page,
  options: { permissions?: string[]; monitor?: MonitorResponder } = {},
): Promise<{ monitorRequests: MonitorRequest[] }> {
  const monitorRequests: MonitorRequest[] = [];

  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'open-api-monitor-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return reply({
        admin: {
          id: 1,
          username: 'monitor-admin',
          nickname: '监控管理员',
          permissions: options.permissions ?? ['open_api.view'],
        },
      });
    }
    if (url.pathname.endsWith('/open-api/config')) return reply(CONFIG);
    if (url.pathname.endsWith('/open-api/keys') && method === 'GET') {
      return reply({ list: [], total: 0, page: 1, page_size: 20 });
    }
    if (url.pathname.endsWith('/open-api/upstream-usage-logs')) {
      return reply({ list: [], total: 0, page: 1, page_size: 20 });
    }
    if (url.pathname.endsWith('/open-api/monitor') && method === 'GET') {
      const index = monitorRequests.length;
      monitorRequests.push({ params: url.searchParams, headers: route.request().headers() });
      if (options.monitor) return options.monitor({ route, params: url.searchParams, index });
      return reply(makeAdminReport());
    }
    return reply({});
  });

  return { monitorRequests };
}

async function openAdminPage(page: Page) {
  await page.goto('/admin/open-api', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.open-api-page')).toBeVisible();
}

/** 按卡片标题定位面板卡片，避免命中内含同名样本说明的指标卡。 */
function monitorCard(page: Page, title: string) {
  return page.locator('.monitor-card').filter({ has: page.locator('.monitor-card__title', { hasText: title }) });
}

test.describe('管理端开放接口监控', () => {
  test('仅 open_api.view 权限即可看到监控标签并展示全站数据', async ({ page }) => {
    const { monitorRequests } = await mockAdminApi(page, { permissions: ['open_api.view'] });
    await openAdminPage(page);

    const monitorTab = page.locator('.t-tabs__nav-item', { hasText: 'API 监控' });
    await expect(monitorTab).toBeVisible();
    // 原有配置与密钥管理标签仍在
    await expect(page.locator('.t-tabs__nav-item', { hasText: '配置' })).toBeVisible();
    await expect(page.locator('.t-tabs__nav-item', { hasText: '密钥管理' })).toBeVisible();
    expect(monitorRequests).toHaveLength(0);

    await monitorTab.click();
    await expect(monitorTab).toHaveClass(/t-is-active/);
    await expect(page.locator('.monitor-metric[data-metric="calls"]')).toContainText('1,000');
    await expect(page.locator('.monitor-metric[data-metric="rate"]')).toContainText('95%');
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    await expect(page.locator('.monitor-metric[data-metric="unassigned"]')).toContainText('3');

    // 管理端额外展示用户排行，并在最近失败 / 慢调用里展示 user_id
    const usersCard = monitorCard(page, '用户排行');
    await expect(usersCard).toContainText('#77');
    const recentCard = monitorCard(page, '最近失败');
    await expect(recentCard).toContainText('#77');
    await expect(recentCard).toContainText('req-admin-1');
    const slowCard = monitorCard(page, '慢调用');
    await expect(slowCard).toContainText('GET /v2/services/101');
    await expect(slowCard).toContainText('980 ms');
    // 后端新增的告警事件与平台限流状态为可选字段，有值时展示、缺失时不影响页面
    const alertsCard = monitorCard(page, '告警与恢复');
    await expect(alertsCard).toContainText('连续服务端错误');
    await expect(page.locator('.monitor-alert')).toContainText('平台近期触发限流，最后一次发生于');

    // 表格在窄屏内横向滚动，不得把页面或监控面板撑出横向溢出
    const overflow = await page.evaluate(() => {
      const monitor = document.querySelector('.api-monitor');
      return {
        page: document.documentElement.scrollWidth - window.innerWidth,
        monitor: monitor ? monitor.scrollWidth - monitor.clientWidth : 0,
      };
    });
    expect(overflow.page, '页面整体不应被监控表格撑出横向滚动').toBeLessThanOrEqual(1);
    expect(overflow.monitor, '监控面板内部不应出现横向溢出').toBeLessThanOrEqual(1);

    expect(monitorRequests).toHaveLength(1);
    expect(monitorRequests[0].params.get('days')).toBe('1');
    expect(monitorRequests[0].params.has('user_id')).toBe(false);
    expect(monitorRequests[0].params.has('key_id')).toBe(false);
    expect(monitorRequests[0].params.has('status')).toBe(false);
    expect(monitorRequests[0].headers['cache-control']).toBe('no-cache');
    expect(monitorRequests[0].headers.pragma).toBe('no-cache');
  });

  test('days/status/key_id/user_id 组合筛选、非法 ID 与重置', async ({ page }) => {
    const { monitorRequests } = await mockAdminApi(page, { permissions: ['open_api.view'] });
    await openAdminPage(page);
    await page.locator('.t-tabs__nav-item', { hasText: 'API 监控' }).click();
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(1);

    await page.getByRole('button', { name: '近 7 天' }).click();
    await expect.poll(() => monitorRequests.length).toBe(2);
    expect(monitorRequests[1].params.get('days')).toBe('7');

    await page.locator('.monitor-filter--status').click();
    await page.locator('.t-popup:visible .t-select-option', { hasText: 'HTTP 500' }).click();
    await expect.poll(() => monitorRequests.length).toBe(3);
    expect(monitorRequests[2].params.get('days')).toBe('7');
    expect(monitorRequests[2].params.get('status')).toBe('500');

    await page.locator('.monitor-filter--user input').fill('42');
    await page.locator('.monitor-filter--key input').fill('12');
    await page.getByRole('button', { name: '查询' }).click();
    await expect.poll(() => monitorRequests.length).toBe(4);
    expect(monitorRequests[3].params.get('days')).toBe('7');
    expect(monitorRequests[3].params.get('status')).toBe('500');
    expect(monitorRequests[3].params.get('user_id')).toBe('42');
    expect(monitorRequests[3].params.get('key_id')).toBe('12');

    const meta = page.locator('.monitor-meta');
    await expect(meta).toContainText('近 7 天');
    await expect(meta).toContainText('HTTP 500');
    await expect(meta).toContainText('用户 ID #42');
    await expect(meta).toContainText('密钥 ID #12');

    // 非法用户 ID 不发请求，并给出校验提示
    await page.locator('.monitor-filter--user input').fill('abc');
    await page.getByRole('button', { name: '查询' }).click();
    await expect(page.locator('.monitor-problem')).toContainText('请输入有效的正整数 ID');
    expect(monitorRequests).toHaveLength(4);

    // 重置回 1 天且不带筛选
    await page.getByRole('button', { name: '重置' }).click();
    await expect.poll(() => monitorRequests.length).toBe(5);
    expect(monitorRequests[4].params.get('days')).toBe('1');
    expect(monitorRequests[4].params.has('status')).toBe(false);
    expect(monitorRequests[4].params.has('key_id')).toBe(false);
    expect(monitorRequests[4].params.has('user_id')).toBe(false);
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
  });

  test('监控接口 403 显示友好权限提示，重试恢复后可加载', async ({ page }) => {
    const state = { forbidden: true };
    const { monitorRequests } = await mockAdminApi(page, {
      permissions: ['open_api.view'],
      monitor: async ({ route }) => {
        if (state.forbidden) {
          return route.fulfill({
            status: 403,
            contentType: 'application/json',
            body: JSON.stringify({ code: 40300, message: '无权限访问' }),
          });
        }
        return route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({ code: 0, data: makeAdminReport() }),
        });
      },
    });

    await openAdminPage(page);
    await page.locator('.t-tabs__nav-item', { hasText: 'API 监控' }).click();

    const alert = page.locator('.monitor-alert');
    await expect(alert).toContainText('当前管理员账号没有查看开放接口监控的权限');
    await expect(alert).toContainText('open_api.view');
    expect(monitorRequests).toHaveLength(1);

    state.forbidden = false;
    await alert.getByRole('button', { name: '重试' }).click();
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(2);
  });

  test('open_api.manage 隐含 open_api.view，可进入并加载监控', async ({ page }) => {
    const { monitorRequests } = await mockAdminApi(page, { permissions: ['open_api.manage'] });
    await openAdminPage(page);
    await expect(page.locator('.t-tabs__nav-item', { hasText: 'API 监控' })).toBeVisible();
    await page.locator('.t-tabs__nav-item', { hasText: 'API 监控' }).click();
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(1);
  });

  test('缺少 open_api.view 权限时不渲染监控标签', async ({ page }) => {
    await mockAdminApi(page, { permissions: ['dashboard.view'] });
    await page.goto('/admin/open-api', { waitUntil: 'domcontentloaded' });
    // 页面可能仍渲染但监控标签必须隐藏，也可能被路由守卫送走；两种情况都不应出现监控标签
    await expect(page.locator('.t-tabs__nav-item', { hasText: 'API 监控' })).toHaveCount(0);
  });
});
