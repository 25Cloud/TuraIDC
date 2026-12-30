import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 客户端「API 监控」分区回归。
 *
 * 覆盖：
 *  1) 在既有「API 凭据」页新增 monitor 标签，默认仍落到开放接口密钥，?tab=monitor 深链可用；
 *  2) 监控请求只来自登录态范围，查询串永远不带 user_id（后端校验为 missing）；
 *  3) 时间窗 1/7/30 天、状态筛选、密钥筛选与刷新都按主分支参数重新请求；
 *  4) 汇总指标（调用量 / 成功率 / 失败 / 429 / 5xx / 未归属 / 平均耗时 / P95）与样本口径说明正确展示；
 *  5) 加载态、错误重试、空态与筛选后空态；
 *  6) 慢请求先发后回的竞态下，旧响应不会覆盖新时间窗的结果。
 */

const USER_INFO = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '0.00',
  is_verified: 0,
  created_at: '2026-08-20 10:00:00',
};

const API_KEYS: Record<string, any> = {
  list: [
    {
      id: 12,
      name: '生产密钥',
      key_prefix: 'tura_prod',
      secret_last4: '1234',
      scopes: { orders: 'read' },
      expires_at: null,
      ip_allowlist: [],
      status: 'enabled',
      last_used_at: null,
      created_at: '2026-12-01 10:00:00',
    },
    {
      id: 34,
      name: '测试密钥',
      key_prefix: 'tura_test',
      secret_last4: '5678',
      scopes: { products: 'read' },
      expires_at: null,
      ip_allowlist: [],
      status: 'enabled',
      last_used_at: null,
      created_at: '2026-12-02 10:00:00',
    },
  ],
};

function makeReport(): Record<string, any> {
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
    codes: [
      { status: 429, business: 42900, calls: 12 },
      { status: 500, business: null, calls: 8 },
    ],
    recent: [
      {
        id: 9001,
        key_id: 12,
        time: '2026-12-30 11:05:00',
        method: 'GET',
        path: '/v2/services/101',
        status: 500,
        business: 50000,
        request_id: 'req-failed-1',
        ms: 812,
      },
    ],
    slow: [
      {
        id: 9002,
        key_id: 12,
        time: '2026-12-30 11:06:00',
        method: 'GET',
        path: '/v2/products',
        status: 200,
        business: 0,
        request_id: 'req-slow-1',
        ms: 980,
      },
    ],
    keys: [{ id: 12, calls: 800, failures: 30, name: '生产密钥', key_prefix: 'tura_prod' }],
    users: [],
    routes: [{ route: 'GET /v2/services/{id}', calls: 500, failures: 25, elapsed: 90000, avg_ms: 180 }],
    days: 1,
    bucket: 'hour',
    from: '2026-12-30',
    as_of: '2026-12-30 11:30:00',
    timezone: 'Asia/Shanghai',
    sample_limit: 2000,
  };
}

function emptyReport(): Record<string, any> {
  return {
    ...makeReport(),
    summary: {
      calls: 0,
      success: 0,
      failures: 0,
      success_rate: null,
      avg_ms: null,
      p95: null,
      sample: 0,
      limited: 0,
      server_errors: 0,
      unassigned: 0,
    },
    trend: [
      {
        label: '10:00',
        bucket: '2026-12-30 10:00',
        calls: 0,
        failures: 0,
        limited: 0,
        server_errors: 0,
        unassigned: 0,
        elapsed: 0,
        avg_ms: null,
        success_rate: null,
      },
    ],
    codes: [],
    recent: [],
    slow: [],
    keys: [],
    routes: [],
    failed_routes: [],
  };
}

function reportWithP95(p95: number): Record<string, any> {
  const report = makeReport();
  return { ...report, summary: { ...report.summary, p95 } };
}

interface MonitorRequest {
  params: URLSearchParams;
  headers: Record<string, string>;
}

type MonitorResponder = (context: { route: Route; params: URLSearchParams; index: number }) => Promise<void> | void;

/** 装配客户端接口桩；传入 monitor 时由用例自行决定监控接口的响应。 */
async function mockClientApi(page: Page, monitor?: MonitorResponder): Promise<{ monitorRequests: MonitorRequest[] }> {
  const monitorRequests: MonitorRequest[] = [];

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'api-monitor-e2e-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return reply(USER_INFO);
    if (url.pathname.endsWith('/auth/notification-preferences')) return reply({});
    if (url.pathname.endsWith('/api-keys') && method === 'GET') return reply(API_KEYS);
    if (url.pathname.endsWith('/api-keys/monitor') && method === 'GET') {
      const index = monitorRequests.length;
      monitorRequests.push({ params: url.searchParams, headers: route.request().headers() });
      if (monitor) return monitor({ route, params: url.searchParams, index });
      return reply(makeReport());
    }
    return reply({});
  });

  return { monitorRequests };
}

async function openMonitor(page: Page, path = '/client/api-keys?tab=monitor') {
  await page.goto(path, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.api-key-hero__title')).toHaveText('API 凭据');
}

/** 按卡片标题定位面板卡片，避免命中内含同名样本说明的指标卡。 */
function monitorCard(page: Page, title: string) {
  return page.locator('.monitor-card').filter({ has: page.locator('.monitor-card__title', { hasText: title }) });
}

test.describe('客户端 API 监控', () => {
  test('新增 monitor 标签、默认仍为密钥分区，深链切换并保留上游入口', async ({ page }) => {
    const { monitorRequests } = await mockClientApi(page);
    await page.goto('/client/api-keys', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.api-key-hero__title')).toHaveText('API 凭据');

    await expect(page.locator('.t-tabs__nav-item', { hasText: '开放接口密钥' })).toHaveClass(/t-is-active/);
    await expect(page.locator('.t-tabs__nav-item', { hasText: 'API 监控' })).toBeVisible();
    await expect(page.locator('.t-tabs__nav-item', { hasText: '魔方财务对接' })).toBeVisible();
    // 未切到监控分区前不请求监控接口
    expect(monitorRequests).toHaveLength(0);

    await page.locator('.t-tabs__nav-item', { hasText: 'API 监控' }).click();
    await expect(page).toHaveURL(/\/client\/api-keys\?tab=monitor$/);
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(1);

    // 深链刷新后仍落在监控分区
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('.t-tabs__nav-item', { hasText: 'API 监控' })).toHaveClass(/t-is-active/);
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(2);
  });

  test('只发本人范围参数不带 user_id，时间窗/状态/密钥/刷新与指标口径', async ({ page }) => {
    const { monitorRequests } = await mockClientApi(page);
    await openMonitor(page);

    await expect(page.locator('.monitor-metric[data-metric="calls"]')).toContainText('1,000');
    await expect(page.locator('.monitor-metric[data-metric="rate"]')).toContainText('95%');
    await expect(page.locator('.monitor-metric[data-metric="failures"]')).toContainText('50');
    await expect(page.locator('.monitor-metric[data-metric="limited"]')).toContainText('12');
    await expect(page.locator('.monitor-metric[data-metric="errors"]')).toContainText('8');
    await expect(page.locator('.monitor-metric[data-metric="unassigned"]')).toContainText('3');
    await expect(page.locator('.monitor-metric[data-metric="avg"]')).toContainText('120 ms');
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');

    // 样本口径必须说明 P95 / 路由 / 慢调用来自最近样本，且不出现「缓存 30 秒」等不实文案
    const sampleText = page.locator('.monitor-sample');
    await expect(sampleText).toContainText('最近 2,000 条调用样本');
    await expect(sampleText).toContainText('当前样本 400 条');
    const basisText = await page.locator('.monitor-basis').textContent();
    expect(basisText).toContain('状态筛选作用于调用指标与明细');
    expect(basisText).not.toContain('缓存 30 秒');

    // 首次请求：days=1，不带 user_id / status / key_id
    expect(monitorRequests).toHaveLength(1);
    expect(monitorRequests[0].params.get('days')).toBe('1');
    expect(monitorRequests[0].params.has('user_id')).toBe(false);
    expect(monitorRequests[0].params.has('status')).toBe(false);
    expect(monitorRequests[0].params.has('key_id')).toBe(false);
    expect(monitorRequests[0].headers['cache-control']).toBe('no-cache');
    expect(monitorRequests[0].headers.pragma).toBe('no-cache');

    // 汇总明细：异常码、热门密钥、路由、最近失败、慢调用
    await expect(monitorCard(page, '异常分析')).toContainText('42900');
    await expect(monitorCard(page, '异常分析')).toContainText('降低并发，按限流提示延后重试');
    await expect(monitorCard(page, '密钥排行')).toContainText('#12 生产密钥');
    await expect(monitorCard(page, '热门路由')).toContainText('GET /v2/services/{id}');
    await expect(monitorCard(page, '最近失败')).toContainText('req-failed-1');
    await expect(monitorCard(page, '慢调用')).toContainText('GET /v2/products');
    await expect(monitorCard(page, '慢调用')).toContainText('980 ms');

    // 趋势条可聚焦/点击切换当前桶，aria-label 带可读统计
    const firstBar = page.locator('.monitor-bar').first();
    await expect(firstBar).toHaveAttribute('aria-label', /10:00.*调用量 600.*失败次数 20.*耗时 100 ms/);
    await expect(page.locator('.monitor-legend')).toContainText('11:00');
    await firstBar.click();
    await expect(page.locator('.monitor-legend')).toContainText('10:00');
    await expect(page.locator('.monitor-legend')).toContainText('调用量 600');

    // 切 7 天窗
    await page.getByRole('button', { name: '近 7 天' }).click();
    await expect.poll(() => monitorRequests.length).toBe(2);
    expect(monitorRequests[1].params.get('days')).toBe('7');
    expect(monitorRequests[1].params.has('user_id')).toBe(false);
    await expect(page.locator('.monitor-meta')).toContainText('近 7 天');

    // 状态筛选 HTTP 500
    await page.locator('.monitor-filter--status').click();
    await page.locator('.t-popup:visible .t-select-option', { hasText: 'HTTP 500' }).click();
    await expect.poll(() => monitorRequests.length).toBe(3);
    expect(monitorRequests[2].params.get('days')).toBe('7');
    expect(monitorRequests[2].params.get('status')).toBe('500');
    expect(monitorRequests[2].params.has('user_id')).toBe(false);

    // 刷新沿用当前筛选
    await page.getByRole('button', { name: '刷新' }).click();
    await expect.poll(() => monitorRequests.length).toBe(4);
    expect(monitorRequests[3].params.get('days')).toBe('7');
    expect(monitorRequests[3].params.get('status')).toBe('500');
    expect(monitorRequests[3].params.has('user_id')).toBe(false);

    // 本人密钥筛选
    await page.locator('.monitor-filter--key').click();
    await page.locator('.t-popup:visible .t-select-option', { hasText: '#12 生产密钥' }).click();
    await expect.poll(() => monitorRequests.length).toBe(5);
    expect(monitorRequests[4].params.get('days')).toBe('7');
    expect(monitorRequests[4].params.get('status')).toBe('500');
    expect(monitorRequests[4].params.get('key_id')).toBe('12');
    expect(monitorRequests[4].params.has('user_id')).toBe(false);
    await expect(page.getByRole('button', { name: '查看调用日志' })).toBeVisible();

    // 重置回到 1 天、无筛选
    await page.getByRole('button', { name: '重置' }).click();
    await expect.poll(() => monitorRequests.length).toBe(6);
    expect(monitorRequests[5].params.get('days')).toBe('1');
    expect(monitorRequests[5].params.has('status')).toBe(false);
    expect(monitorRequests[5].params.has('key_id')).toBe(false);
    expect(monitorRequests[5].params.has('user_id')).toBe(false);
  });

  test('加载态、错误重试与空态（含筛选后空态）', async ({ page }) => {
    let monitorCount = 0;
    const { monitorRequests } = await mockClientApi(page, async ({ route, params }) => {
      monitorCount += 1;
      if (monitorCount === 1) {
        await new Promise((resolve) => setTimeout(resolve, 600));
        return route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({ code: 50000, message: '监控暂时不可用' }),
        });
      }
      if (params.get('status') === '429') {
        return route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({ code: 0, data: emptyReport() }),
        });
      }
      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: makeReport() }),
      });
    });

    await openMonitor(page);
    // 首次请求未返回时显示加载态
    await expect(page.locator('.monitor-loading')).toBeVisible();
    await expect(page.locator('.monitor-loading')).toContainText('正在读取监控数据');
    await expect(page.locator('.monitor-alert')).toContainText('暂时无法读取统计，请重试。');
    expect(monitorRequests).toHaveLength(1);

    // 重试恢复后展示指标
    await page.locator('.monitor-alert').getByRole('button', { name: '重试' }).click();
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('480 ms');
    expect(monitorRequests).toHaveLength(2);

    // 清空时间窗以外都为空（不带调用记录）：切到 HTTP 429 后 mock 返回空报表
    await page.locator('.monitor-filter--status').click();
    await page.locator('.t-popup:visible .t-select-option', { hasText: 'HTTP 429' }).click();
    await expect(page.getByText('所选筛选条件下没有调用记录')).toBeVisible();
    await expect(page.locator('.monitor-metric')).toHaveCount(0);
    expect(monitorRequests).toHaveLength(3);
    expect(monitorRequests[2].params.get('status')).toBe('429');
    expect(monitorRequests[2].params.has('user_id')).toBe(false);
  });

  test('慢请求先发后回时不覆盖新时间窗的结果', async ({ page }) => {
    const { monitorRequests } = await mockClientApi(page, async ({ route, index }) => {
      if (index === 0) {
        await new Promise((resolve) => setTimeout(resolve, 900));
        return route.fulfill({
          contentType: 'application/json',
          body: JSON.stringify({ code: 0, data: reportWithP95(111) }),
        });
      }
      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: reportWithP95(777) }),
      });
    });

    await openMonitor(page);
    await expect(page.locator('.monitor-loading')).toBeVisible();
    await page.getByRole('button', { name: '近 7 天' }).click();

    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('777 ms');
    expect(monitorRequests).toHaveLength(2);
    expect(monitorRequests[0].params.get('days')).toBe('1');
    expect(monitorRequests[1].params.get('days')).toBe('7');

    // 等首个慢响应回来之后，界面必须仍是新时间窗的数据
    await page.waitForTimeout(1100);
    await expect(page.locator('.monitor-metric[data-metric="p95"]')).toContainText('777 ms');
    await expect(page.locator('.monitor-meta')).toContainText('近 7 天');
    await expect(page.locator('.monitor-alert')).toHaveCount(0);
  });

  test('接口返回异常结构时降级为错误态而不是崩溃', async ({ page }) => {
    await mockClientApi(page, async ({ route }) => {
      return route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 0, data: null }),
      });
    });

    await openMonitor(page);
    await expect(page.locator('.monitor-alert')).toContainText('暂时无法读取统计，请重试。');
    await expect(page.locator('.monitor-metric')).toHaveCount(0);
  });
});
