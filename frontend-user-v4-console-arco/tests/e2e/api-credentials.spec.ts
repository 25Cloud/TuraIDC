import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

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

const UPSTREAM_STATUS = {
  enabled: true,
  username: 'zjmf_1_abc123',
  has_password: true,
  login_url: 'https://console.example.test/api/v2/zjmf/zjmf_api_login',
  ip_allowlist: ['203.0.113.0/24'],
  expires_at: '2026-12-31 00:00:00',
  is_expired: false,
  last_used_at: '2026-09-16 10:00:00',
};

/**
 * 装配「API 凭据」页的接口桩。
 *
 * onPolicySave 捕获 PUT /v2/client/upstream-api/policy 的请求体，
 * 用来断言安全策略表单确实把白名单与有效期提交到了魔方链路。
 */
async function mockClientApi(
  page: Page,
  options: { onPolicySave?: (body: unknown) => void; enabled?: boolean; failStatusOnce?: boolean } = {},
) {
  const { onPolicySave } = options;
  let enabled = options.enabled ?? true;
  let failStatus = options.failStatusOnce;

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'api-credentials-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER_INFO);
    }
    if (url.pathname.endsWith('/auth/notification-preferences')) {
      return respond({});
    }
    if (url.pathname.endsWith('/upstream-api') && method === 'GET') {
      if (failStatus) {
        failStatus = false;
        return respond(null);
      }
      return respond(enabled ? UPSTREAM_STATUS : { ...UPSTREAM_STATUS, enabled, username: '', has_password: false });
    }
    if (/\/upstream-api\/(?:enable|reset-password)$/.test(url.pathname) && method === 'POST') {
      enabled = true;
      return respond({ ...UPSTREAM_STATUS, password: crypto.randomUUID() });
    }
    if (url.pathname.endsWith('/upstream-api/policy') && method === 'PUT') {
      onPolicySave?.(route.request().postDataJSON());
      return respond(UPSTREAM_STATUS);
    }
    if (url.pathname.endsWith('/api-keys') && method === 'GET') {
      return respond({ list: [] });
    }

    return respond({});
  });
}

// 侧边栏菜单项文案来自路由 meta.title；旧的「上游 API 对接」入口已合并到本页。
async function openApiCredentials(page: Page, path = '/client/api-keys') {
  await page.goto(path, { waitUntil: 'domcontentloaded' });
  const title = page.getByRole('heading', { name: 'API 凭据', level: 1, exact: true });
  await expect(title).toBeVisible();
  await expect(title).toHaveCSS('font-size', '16px');
}

test.describe('API 凭据页（开放接口密钥 + 魔方财务对接合并）', () => {
  test('快捷权限组合可叠加，筛选和清空只影响匹配项，撤销可恢复', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    const rows = modal.locator('.scope-matrix__row');
    const search = modal.getByPlaceholder('搜索权限名称或标识');
    await modal.getByLabel('密钥名称').fill('quote');
    await modal.getByRole('button', { name: '商品报价' }).click();
    await expect(rows).toHaveCount(3);
    await expect(rows.locator('input[value="read"]:checked')).toHaveCount(3);
    await expect(modal.locator('.scope-matrix__warning')).toHaveCount(0);
    await expect(modal.getByText('批量报价', { exact: true })).toBeVisible();
    await modal.getByRole('button', { name: '实例监控' }).click();
    await expect(rows).toHaveCount(9);
    await modal.getByRole('button', { name: '撤销' }).click();
    await expect(rows).toHaveCount(3);
    await search.fill('batch_quotes');
    await modal.getByRole('button', { name: '清空匹配项' }).click();
    await expect(modal.getByText('已选 2', { exact: true })).toBeVisible();
    await modal.getByText('全部', { exact: true }).click();
    await modal.getByRole('button', { name: '勾选查询项 (1)' }).click();
    await search.fill('');
    await modal.getByRole('button', { name: '清空已选' }).click();
    await expect(modal.getByText('已选 0', { exact: true })).toBeVisible();
    await modal.getByRole('button', { name: '撤销' }).click();
    const sent = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await sent).postDataJSON().scopes).toEqual({ products: 'read', catalog: 'read', batch_quotes: 'read' });
  });

  test('快捷权限批量勾选只补充查询权限，写入授权保持不变', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    const rows = modal.locator('.scope-matrix__row');
    await modal.getByLabel('密钥名称').fill('reads');
    await rows.filter({ hasText: '订单与账单' }).getByText('读写').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    await modal.getByRole('button', { name: '勾选查询项 (28)' }).click();
    await expect(rows.locator('input[value="write"]:checked')).toHaveCount(1);
    await expect(rows.locator('input[value="read"]:checked')).toHaveCount(28);
    await expect(rows.locator('input[value="none"]:checked')).toHaveCount(34);
    await expect(modal.getByText('已选 29', { exact: true })).toBeVisible();
    const sent = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    const scopes = (await sent).postDataJSON().scopes;
    expect(scopes.orders).toBe('write');
    expect(Object.keys(scopes)).toHaveLength(29);
    expect(scopes.password_reset).toBeUndefined();
  });

  test('快捷权限编辑保留原授权，对接写权限需确认，关闭弹窗丢弃未保存的选择', async ({ page }) => {
    await mockClientApi(page);
    const key = { id: 51, name: 'old', status: 'enabled', scopes: { products: 'write', tickets: 'read' } };
    await page.route('**/api/v2/client/api-keys', (route) =>
      route.fulfill({ json: { code: 0, data: { list: [key] } } }),
    );
    const updates: unknown[] = [];
    await page.route('**/api/v2/client/api-keys/51', (route) => {
      updates.push(route.request().postDataJSON().scopes);
      return route.fulfill({ json: { code: 0, data: { key } } });
    });
    await openApiCredentials(page);
    const edit = page.getByRole('button', { name: '编辑', exact: true }).first();
    await edit.click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByRole('button', { name: '财务对账' }).click();
    await expect(modal.getByText('已选 9', { exact: true })).toBeVisible();
    await modal.getByRole('button', { name: '取消' }).click();
    await expect(modal).toBeHidden();
    await edit.click();
    await expect(modal.getByRole('button', { name: '撤销' })).toBeDisabled();
    const tura = modal.getByRole('button', { name: 'TuraIDC 对接' });
    await tura.click();
    const confirm = page.locator('.arco-modal').filter({ hasText: '扣款、重装或重启实例' });
    await confirm.getByRole('button', { name: '取消' }).click();
    await expect(modal.getByText('已选 2', { exact: true })).toBeVisible();
    await tura.click();
    await confirm.getByRole('button', { name: '添加权限' }).click();
    await expect(modal.getByText('已选 6', { exact: true })).toBeVisible();
    await expect(modal.getByText('含写入 3 项', { exact: true })).toBeVisible();
    await expect(tura).toBeDisabled();
    expect(
      await modal.evaluate((el) => el.scrollWidth <= el.clientWidth && el.getBoundingClientRect().width <= innerWidth),
    ).toBeTruthy();
    expect(updates).toHaveLength(0);
    await modal.getByRole('button', { name: '保存' }).click();
    await expect(modal).toBeHidden();
    expect(updates).toEqual([
      { ...key.scopes, orders: 'write', services: 'write', finance: 'read', batch_quotes: 'read' },
    ]);
  });

  test('实例操作默认关闭，单独授权创建快照不会同时授权删除', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    const search = modal.locator('.scope-matrix input').first();
    await search.fill('instance_profile');
    await expect(modal.locator('.scope-matrix__row')).toHaveCount(1);
    await expect(modal.locator('.scope-matrix__row')).toContainText('名称和备注');
    await search.fill('');
    await expect(modal.locator('.scope-matrix__row')).toHaveCount(63);
    await modal.getByLabel('密钥名称').fill('snapshot-only');
    const rows = modal.locator('.scope-matrix__row').filter({ hasText: '允许操作' });
    await expect(rows).toHaveCount(34);
    await expect(rows.locator('input[value="none"]:checked')).toHaveCount(34);
    await rows
      .filter({ has: page.getByText('创建快照', { exact: true }) })
      .getByText('允许操作')
      .click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ snapshot_create: 'write' });
  });

  test('安全组查询和规则写入分开授权，恢复快照默认关闭并提示覆盖风险', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByLabel('密钥名称').fill('security-options');
    const rows = modal.locator('.scope-matrix__row');
    const options = rows.filter({ hasText: '安全组管理查询' });
    await expect(options.locator('input[value="write"]')).toHaveCount(0);
    await options.getByText('只读').click();
    await rows.filter({ hasText: '新增防火墙规则' }).getByText('允许操作').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    await expect(modal.getByText(/恢复会覆盖当前实例数据/)).toBeVisible();
    await expect(rows.filter({ hasText: '恢复快照' }).locator('input[value="none"]')).toBeChecked();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ security_options: 'read', rule_create: 'write' });
  });

  test('策略查询仅允许只读，绑定磁盘不会授予解绑、修改或删除权限', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByLabel('密钥名称').fill('snapshot-policies');
    const rows = modal.locator('.scope-matrix__row');
    const read = rows.filter({ hasText: '查询快照策略与磁盘' });
    await expect(read.locator('input[value="write"]')).toHaveCount(0);
    await read.getByText('只读').click();
    await rows.filter({ hasText: '策略绑定磁盘' }).getByText('允许操作').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    await expect(modal.getByText(/自动快照会占用配额/)).toBeVisible();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ snapshot_policies: 'read', policy_attach: 'write' });
  });

  test('工单只读和回复独立授权，不会获得订单取消或支付记录权限', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByLabel('密钥名称').fill('support');
    const rows = modal.locator('.scope-matrix__row');
    const read = rows.filter({ hasText: '工单与回复查询' });
    await expect(read.locator('input[value="write"]')).toHaveCount(0);
    await expect(rows.filter({ hasText: '取消未支付订单' }).locator('input[value="none"]:checked')).toHaveCount(1);
    await read.getByText('只读').click();
    await rows.filter({ hasText: '回复工单' }).getByText('允许操作').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ tickets: 'read', ticket_reply: 'write' });
  });

  test('密码重置独立授权，救援和 VNC 默认关闭', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByLabel('密钥名称').fill('support');
    const rows = modal.locator('.scope-matrix__row');
    for (const name of ['重置实例密码', '进入救援模式', '退出救援模式', '获取临时 VNC 连接']) {
      await expect(rows.filter({ hasText: name }).locator('input[value="none"]:checked')).toHaveCount(1);
    }
    const read = rows.filter({ hasText: '实时电源状态' });
    await expect(read.locator('input[value="write"]')).toHaveCount(0);
    await expect(rows.filter({ hasText: '取消未支付订单' }).locator('input[value="none"]:checked')).toHaveCount(1);
    await read.getByText('只读').click();
    await rows.filter({ hasText: '重置实例密码' }).getByText('允许操作').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ runtime: 'read', password_reset: 'write' });
  });

  test('批量操作与通知管理独立授权', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);
    await page.getByRole('button', { name: '创建密钥' }).click();
    const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
    await modal.getByLabel('密钥名称').fill('support');
    const rows = modal.locator('.scope-matrix__row');
    for (const name of ['批量电源操作', '管理 Webhook 订阅', '重试 Webhook 投递', '批量设置自动续费']) {
      await expect(rows.filter({ hasText: name }).locator('input[value="none"]:checked')).toHaveCount(1);
    }
    const read = rows.filter({ hasText: 'Webhook 订阅查询' });
    await expect(read.locator('input[value="write"]')).toHaveCount(0);
    await expect(rows.filter({ hasText: '取消未支付订单' }).locator('input[value="none"]:checked')).toHaveCount(1);
    await read.getByText('只读').click();
    await rows.filter({ hasText: '批量电源操作' }).getByText('允许操作').click();
    await page.getByRole('button', { name: '添加权限', exact: true }).click();
    const request = page.waitForRequest((req) => req.method() === 'POST' && req.url().endsWith('/api-keys'));
    await modal.getByRole('button', { name: '保存' }).click();
    expect((await request).postDataJSON().scopes).toEqual({ webhooks: 'read', batch_power: 'write' });
  });

  test('按下游系统复制各自的上游地址，共用同一套凭据和策略', async ({ page }) => {
    await mockClientApi(page);
    await page.addInitScript(() => {
      let copied = '';
      Object.defineProperty(navigator, 'clipboard', {
        value: {
          writeText: async (text: string) => {
            copied = text;
          },
          readText: async () => copied,
        },
      });
    });
    await openApiCredentials(page);

    // 默认落在开放接口密钥分区
    await expect(page.locator('.arco-tabs-tab', { hasText: '开放接口密钥' })).toHaveClass(/arco-tabs-tab-active/);

    await page.locator('.arco-tabs-tab', { hasText: '魔方财务对接（含 V10）' }).click();

    const panel = page.locator('.upstream-panel');
    await expect(panel).toBeVisible();
    const addresses = panel.getByRole('region', { name: '上游接入地址' });
    const business = addresses.locator('.endpoint', { hasText: '魔方业务 V10' });
    const finance = addresses.locator('.endpoint', { hasText: '魔方财务 3.7.6 / 3.8.0' });
    const local = addresses.locator('.endpoint', { hasText: '魔方财务 3.8.1 / 3.8.0' });
    await expect(business).toContainText('供应商类型选「魔方财务」');
    await expect(finance).toContainText('供应商类型选「V10」，使用接口代理');
    await expect(finance).toContainText('仅供联调');
    await expect(finance).toContainText('勿收款');
    await expect(local).toContainText('供应商类型选「智简魔方」，商品使用 mf_cloud 本地代理');
    await expect(local).toContainText('仅供联调');
    await expect(local).toContainText('仅限当前账号获授权的云主机商品');
    await expect(local).toContainText('联调期间请保持商品下架，勿收款');
    await expect(addresses).toContainText('三个入口共用同一组 API 用户名和密码');
    const base = 'https://console.example.test/api/v2/zjmf';
    await expect(addresses.locator('.endpoint code')).toHaveText([base, `${base}/v10`, `${base}/local`]);
    await business.getByRole('button', { name: '复制上游地址（魔方业务 V10）' }).click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(base);
    await finance.getByRole('button', { name: '复制上游地址（魔方财务 3.7.6 / 3.8.0）' }).press('Enter');
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(`${base}/v10`);
    await local.getByRole('button', { name: '复制上游地址（魔方财务 3.8.1 / 3.8.0）' }).click();
    await expect.poll(() => page.evaluate(() => navigator.clipboard.readText())).toBe(`${base}/local`);
    await expect(panel.getByRole('textbox', { name: 'API 用户名' })).toHaveValue(UPSTREAM_STATUS.username);
    expect(await local.locator('.endpoint__address').evaluate((el) => el.scrollWidth <= el.clientWidth)).toBeTruthy();
    expect(await panel.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBeTruthy();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBeTruthy();
    await expect(panel.locator('.arco-form-item', { hasText: 'IP 白名单' }).locator('input')).toHaveValue(
      '203.0.113.0/24',
    );
    await expect(panel.locator('.arco-form-item', { hasText: '有效期' }).locator('input')).toHaveValue(
      '2026-12-31 00:00',
    );
  });

  test('开启和重置密码时均显示三个入口，关闭弹窗后移除一次性凭据', async ({ page }) => {
    await mockClientApi(page, { enabled: false });
    await openApiCredentials(page, '/client/api-keys?tab=upstream');
    for (const action of ['开启上游 API', '重置密码']) {
      await page.getByRole('button', { name: action }).click();
      const dialog = page.locator('.credential-box');
      await expect(dialog).toBeVisible();
      await expect(dialog.locator('.endpoint code')).toHaveText([
        'https://console.example.test/api/v2/zjmf',
        'https://console.example.test/api/v2/zjmf/v10',
        'https://console.example.test/api/v2/zjmf/local',
      ]);
      await expect(dialog.locator('.credential-box__value code').last()).not.toBeEmpty();
      await expect(dialog.locator('.endpoint', { hasText: '魔方财务 3.8.1 / 3.8.0' })).toContainText('勿收款');
      expect(await dialog.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBeTruthy();
      if (action === '开启上游 API') await page.keyboard.press('Escape');
      else await dialog.getByRole('button', { name: '我已保存' }).click();
      await expect(dialog).toBeHidden();
      await expect(page.locator('.credential-box__value code:not(:empty)')).toHaveCount(0);
    }
  });

  test('状态缺失时不提供错误的地址或开启按钮，重新加载后可以复制', async ({ page }) => {
    await mockClientApi(page, { failStatusOnce: true });
    await openApiCredentials(page, '/client/api-keys?tab=upstream');
    await expect(page.getByText('加载上游 API 状态失败')).toBeVisible();
    await expect(page.getByRole('button', { name: '开启上游 API' })).toHaveCount(0);
    await expect(page.locator('.endpoint')).toHaveCount(0);
    await page.getByRole('button', { name: '重新加载' }).click();
    await expect(page.locator('.upstream-panel .endpoint')).toHaveCount(3);
  });

  test('切换标签同步到地址栏，刷新后停留在同一分区', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page);

    await page.locator('.arco-tabs-tab', { hasText: '魔方财务对接' }).click();
    await expect(page).toHaveURL(/\/client\/api-keys\?tab=upstream$/);

    // 地址栏带参刷新后必须仍在魔方财务对接分区（深链可用）
    await page.reload({ waitUntil: 'domcontentloaded' });
    await expect(page.locator('.arco-tabs-tab', { hasText: '魔方财务对接' })).toHaveClass(/arco-tabs-tab-active/);
    await expect(page.locator('.upstream-panel')).toBeVisible();
  });

  test('旧路径 /client/upstream-api 跳转到合并页的对接分区', async ({ page }) => {
    await mockClientApi(page);
    await openApiCredentials(page, '/client/upstream-api');

    await expect(page).toHaveURL(/\/client\/api-keys\?tab=upstream$/);
    await expect(page.locator('.arco-tabs-tab', { hasText: '魔方财务对接' })).toHaveClass(/arco-tabs-tab-active/);
    await expect(page.locator('.upstream-panel')).toBeVisible();
  });

  test('保存安全策略提交白名单与有效期到魔方链路', async ({ page }) => {
    let saved: unknown = null;
    await mockClientApi(page, { onPolicySave: (body) => (saved = body) });
    await openApiCredentials(page, '/client/api-keys?tab=upstream');

    const panel = page.locator('.upstream-panel');
    await panel
      .locator('.arco-form-item', { hasText: 'IP 白名单' })
      .locator('input')
      .fill('198.51.100.9, 198.51.100.0/24');
    await panel.getByRole('button', { name: '保存安全策略' }).click();

    await expect.poll(() => saved).toBeTruthy();
    expect(saved).toMatchObject({
      ip_allowlist: ['198.51.100.9', '198.51.100.0/24'],
      expires_at: '2026-12-31 00:00',
    });
  });
});

test('调试使用一次性授权，写操作只模拟，SDK 和密钥日志可用', async ({ page, isMobile }) => {
  await mockClientApi(page);
  const path = '/api/v2/open/products';
  const ops = [
    {
      id: 'list-products',
      group: 'products',
      path,
      title: '查询商品列表',
      method: 'GET',
      scope: 'products:read',
      errors: [{ status: '403', code: 40300, description: '调试拒绝' }],
      parameters: [{ name: 'page_size', location: 'query', type: 'integer', minimum: 1, maximum: 200, example: 20 }],
      example: { code: 0, data: '模拟商品' },
    },
    {
      id: 'change-service-power',
      group: 'services',
      path: '/api/v2/open/services/{service}/power',
      title: '提交实例电源操作',
      method: 'POST',
      scope: 'services:write',
      parameters: [
        { name: 'service', location: 'path', type: 'integer', required: true, example: 301 },
        { name: 'action', location: 'body', type: 'string', example: 'reboot' },
      ],
      example: { code: 0, data: '模拟电源操作' },
    },
  ];
  const requests: string[] = [];
  const tickets: unknown[] = [];
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          list: [{ id: 11, name: '演示密钥', status: 'enabled', scopes: { products: 'read' }, secret_last4: 'xxxx' }],
        },
      },
    }),
  );
  await page.route('**/api/v2/client/api-keys/11/usage-logs**', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          list: [
            {
              method: 'GET',
              path: 'api/v2/open/products',
              status_code: 429,
              duration_ms: 12,
              created_at: '2026-12-26 00:00:00',
            },
          ],
        },
      },
    }),
  );
  await page.route('**/api/v2/client/developer/**', (route) => {
    const url = route.request().url();
    if (url.endsWith('/ticket')) {
      tickets.push(route.request().postDataJSON());
      return route.fulfill({ json: { code: 0, data: { ticket: 'debug.example' } } });
    }
    if (url.includes('/sdk/')) {
      return route.fulfill({
        json: { code: 0, data: { release: 8, name: 'open_api.py', source: '# SDK', sha256: 'abc' } },
      });
    }
    return route.fulfill({
      json: {
        code: 0,
        data: { release: 8, catalog: { detail: ops, groups: [{ id: 'products', title: '商品' }] }, live: [path] },
      },
    });
  });
  await page.route('**/api/v2/open/**', (route) => {
    requests.push(`${route.request().method()} ${route.request().url()}`);
    expect(route.request().headers().authorization).toBe('Bearer debug.example');
    return route.fulfill({ json: { code: 0, data: '测试商品' } });
  });
  await openApiCredentials(page);
  await page
    .locator(isMobile ? '.record-mobile-list' : '.record-table')
    .getByRole('button', { name: '调试', exact: true })
    .first()
    .click();
  await expect(page).toHaveURL(/tab=debug/);
  const explorer = page.locator('.explorer');
  await expect(explorer).toContainText('查询商品列表');
  await explorer.getByText('仅看真实查询', { exact: false }).click();
  await expect(explorer.locator('.op-list button')).toHaveCount(1);
  await explorer.getByText('仅看真实查询', { exact: false }).click();
  await expect(explorer.locator('.op-list button')).toHaveCount(2);
  const size = explorer.getByLabel('page_size');
  await size.fill('201');
  await expect(explorer.getByText('发送真实查询')).toBeDisabled();
  await size.fill('7');
  await expect(explorer.locator('pre').first()).toContainText('page_size=7');
  await explorer.getByText('模拟请求').click();
  expect(tickets).toHaveLength(0);
  await explorer.getByText('响应示例 · HTTP 200').click();
  await page.getByText('响应示例 · HTTP 403').last().click();
  await expect(explorer).toContainText('调试拒绝');
  expect(tickets).toHaveLength(0);
  await explorer.getByText('发送真实查询').click();
  await expect(explorer).toContainText('测试商品');
  expect(tickets).toEqual([{ key_id: 11, path, release: 8 }]);
  await explorer.getByText('提交实例电源操作').click();
  await expect(explorer.getByText('发送真实查询')).toHaveCount(0);
  await expect(explorer).toContainText('缺少权限');
  await explorer.getByText('模拟请求').click();
  await expect(explorer).toContainText('模拟电源操作');
  await explorer.locator('.status').getByText('补齐权限').click();
  const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
  await modal.getByText('补齐权限').click();
  const confirm = page.locator('.arco-modal').filter({ hasText: '确认写入权限' });
  await expect(confirm).toContainText('可能产生扣费');
  await confirm.getByRole('button', { name: '取消' }).click();
  await expect(modal.getByText('已选 1', { exact: true })).toBeVisible();
  await modal.getByRole('button', { name: '取消' }).click();
  expect(requests).toHaveLength(1);
  expect(tickets).toHaveLength(1);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
  await explorer.locator('.output .arco-select').click();
  await page.getByText('PHP', { exact: true }).last().click();
  await expect(explorer.locator('pre').first()).toContainText('curl_init');
  await explorer.getByText('SDK 中心').click();
  await expect(page.locator('.sdk')).toContainText('php -l OpenApi.php');
  await page.locator('.arco-tabs-tab').filter({ hasText: '在线调试' }).click();
  await explorer.getByRole('button', { name: '调用日志', exact: true }).click();
  await expect(page.locator('.usage')).toContainText('调用过于频繁');
  await page.locator('.arco-tabs-tab').filter({ hasText: 'SDK 中心' }).click();
  await page.locator('.sdk').getByText('Python', { exact: true }).click();
  await expect(page.locator('.sdk')).toContainText('open_api.py');
  const download = page.waitForEvent('download');
  await page.getByText('下载客户端 SDK').click();
  expect((await download).suggestedFilename()).toBe('open_api.py');
});

test('从文档直达指定操作，敏感字段不进入可复制代码', async ({ page }) => {
  await mockClientApi(page);
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({ json: { code: 0, data: { list: [{ id: 22, name: '安全', status: 'enabled' }] } } }),
  );
  let issued = 0;
  const op = {
    id: 'reset-instance-password',
    group: 'services',
    path: '/api/v2/open/services/{service}/password-reset',
    title: '重置实例密码',
    method: 'POST',
    scope: 'password_reset:write',
    example: { code: 0 },
    parameters: [
      { name: 'service', type: 'integer', location: 'path', example: 301, required: true },
      { name: 'idempotency_key', location: 'body', type: 'string', pattern: '^[A-Za-z0-9_-]{16,64}$', required: true },
      ...['password', 'password_confirmation'].map((name) => ({
        name,
        location: 'body',
        type: 'string',
        required: true,
      })),
    ],
  };
  await page.route('**/api/v2/client/developer/**', (route) => {
    if (route.request().method() === 'POST') issued++;
    return route.fulfill({
      json: {
        code: 0,
        data: {
          release: 8,
          live: [],
          catalog: {
            groups: [],
            detail: [
              {
                ...op,
                id: 'list-orders',
                title: '查询订单',
                method: 'GET',
                path: '/api/v2/open/orders',
                parameters: [{ name: 'idempotency_key', location: 'query', type: 'string', maxLength: 64 }],
              },
              op,
            ],
          },
        },
      },
    });
  });
  await openApiCredentials(page, '/client/api-keys?tab=debug&operation=reset-instance-password');
  const panel = page.locator('.explorer');
  await expect(panel.locator('h3')).toHaveText('重置实例密码');
  const secret = 'LOCAL_ONLY_VALUE';
  const input = panel.locator('[id="body.password"]');
  await expect(input).toHaveAttribute('type', 'password');
  await input.fill(secret);
  const confirmation = panel.locator('[id="body.password_confirmation"]');
  await confirmation.fill('DIFFERENT');
  const simulate = panel.getByText('模拟请求', { exact: true });
  await expect(simulate).toBeDisabled();
  await confirmation.fill(secret);
  const nonce = panel.locator('[id="body.idempotency_key"]');
  const first = await nonce.inputValue();
  await nonce.fill('bad!');
  await expect(simulate).toBeDisabled();
  await panel.getByText('生成新标识').click();
  await expect(nonce).not.toHaveValue(first);
  await expect(simulate).toBeEnabled();
  await expect(panel.locator('pre').first()).toContainText('OPEN_API_PASSWORD');
  await expect(panel.locator('pre').first()).not.toContainText(secret);
  await simulate.click();
  await panel.locator('.library summary').click();
  await panel.getByText('保存常用参数', { exact: true }).click();
  await expect(panel.locator('.library article')).toContainText('部分参数需重新填写');
  const saved = await page.evaluate(() => localStorage.getItem('open-api:v1:1:saved:22:8'));
  expect(saved).toContain('path.service');
  expect(saved).not.toContain(secret);
  expect(saved).not.toContain(await nonce.inputValue());
  await panel.locator('.library').getByText('回填').click();
  await expect(input).toHaveValue('');
  await expect(confirmation).toHaveValue('');
  await panel.locator('.library summary').click();
  await panel.getByText('查询订单').click();
  const filter = panel.locator('[id="query.idempotency_key"]');
  await expect(filter).toHaveValue('');
  await expect(panel.getByText('生成新标识')).toHaveCount(0);
  await expect(panel.locator('pre').first()).not.toContainText('idempotency_key');
  await filter.fill('old-123');
  await expect(panel.locator('pre').first()).toContainText('idempotency_key=old-123');
  expect(issued).toBe(0);
});

test('按密钥管理订阅和任务，重试和取消必须确认目标', async ({ page }) => {
  await mockClientApi(page);
  const writes: Record<string, unknown>[] = [];
  const scopes = {
    webhooks: 'read',
    deliveries: 'read',
    batches: 'read',
    webhook_manage: 'write',
    webhook_retry: 'write',
    batch_cancel: 'write',
  };
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({ json: { code: 0, data: { list: [{ id: 11, name: '测试密钥', status: 'enabled', scopes }] } } }),
  );
  await page.route('**/api/v2/client/developer/keys/11/**', (route) => {
    const path = new URL(route.request().url()).pathname;
    const reply = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (route.request().method() === 'POST') {
      writes.push(route.request().postDataJSON());
      return reply(path.endsWith('/create') ? { webhook_id: 9, signing_key: 'one-time-signature' } : {});
    }
    const list = path.endsWith('/webhooks')
      ? [{ webhook_id: 8, host: 'notify.example.test', events: ['batch.finished'], status: 'active' }]
      : path.endsWith('/events')
        ? [{ event: 'batch.finished', allowed: true, scope: 'batches:read' }]
        : path.endsWith('/deliveries')
          ? [{ delivery_id: 5, event_id: 'receipt-5', event: 'batch.finished', status: 'failed', attempts: 3 }]
          : path.endsWith('/items')
            ? [{ service_id: 123, status: 'pending' }]
            : [{ batch_id: 17, action: 'batch_power', status: 'queued', total: 1, counts: { pending: 1, running: 0 } }];
    return reply({ list, total: 1 });
  });
  await openApiCredentials(page, '/client/api-keys?tab=webhooks');
  const button = (name: string) => page.getByRole('button', { name, exact: true }).last();
  await expect(page.getByText('notify.example.test', { exact: false })).toBeVisible();
  await button('创建订阅').click();
  await page.getByPlaceholder('https://example.com/events').fill('https://new.example.test/events');
  await page.getByText('batch.finished · batches:read').click();
  await button('创建订阅').click();
  expect(writes).toHaveLength(0);
  await button('确认执行').click();
  await expect(page.getByText('one-time-signature')).toBeVisible();
  await button('我已保存').click();
  await expect(page.getByText('one-time-signature')).toHaveCount(0);
  await button('投递记录').click();
  await expect(page.getByText('receipt-5')).toBeVisible();
  await button('重试投递').click();
  expect(writes).toHaveLength(1);
  await button('确认执行').click();
  await expect.poll(() => writes.length).toBe(2);
  expect(writes[1]).toMatchObject({ confirm: true, confirm_webhook_id: 8, confirm_delivery_id: 5 });
  await openApiCredentials(page, '/client/api-keys?tab=batches');
  await button('逐台结果').click();
  await expect(page.getByText('实例 #123')).toBeVisible();
  await page.locator('.arco-drawer-close-btn:visible').click();
  await button('取消待执行项').click();
  expect(writes).toHaveLength(2);
  await button('确认执行').click();
  await expect.poll(() => writes.length).toBe(3);
  expect(writes[2]).toMatchObject({ confirm: true, confirm_batch_id: 17 });
  expect(new Set(writes.map((w) => w.idempotency_key)).size).toBe(3);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
});

test('日志按条件从服务端加载并导出', async ({ page }) => {
  await mockClientApi(page);
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({ json: { code: 0, data: { list: [{ id: 11, name: '日志测试', status: 'enabled' }] } } }),
  );
  await page.route('**/api/v2/client/developer/catalog', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          catalog: {
            detail: [{ method: 'GET', path: '/api/v2/open/services/{service}/traffic', scope: 'traffic:read' }],
          },
        },
      },
    }),
  );
  const queries: URLSearchParams[] = [];
  await page.route('**/api/v2/client/api-keys/11/usage-logs**', (route) => {
    queries.push(new URL(route.request().url()).searchParams);
    return route.fulfill({
      json: {
        code: 0,
        data: {
          total: 23,
          insights: {
            sample: 20,
            version: '1.0.0',
            recommended: '1.1.0',
            missing: ['batch_quotes'],
            alerts: ['quotes'],
            ranking: [
              { route: 'GET /api/v2/open/products/{id}/quotes', calls: 20, p95: 113, failures: 3, errors: { 422: 3 } },
            ],
            invoices: [{ id: 91, number: 'TEST-91', amount: '32.00', state: 'review' }],
          },
          trend: [{ day: '2026-12-26', calls: 20, failures: 1, success_rate: 95, avg_ms: 61 }],
          list: [
            { path: 'api/v2/open/services/301/traffic', method: 'GET', business_code: 40300, status_code: 403 },
            { path: 'api/v2/open/orders', method: 'GET', business_code: 42200, request_id: 'req-1', status_code: 422 },
          ],
        },
      },
    });
  });
  await openApiCredentials(page, '/client/api-keys?tab=logs');
  await expect(page.locator('.usage')).toContainText('95%');
  await expect(page.locator('.insights')).toContainText('113');
  await expect(page.locator('.insights')).toContainText('连续报价失败');
  await expect(page.locator('.insights')).toContainText('batch_quotes:read');
  await expect(page.locator('.insights')).toContainText('TEST-91');
  await expect(page.locator('.insights')).toContainText('需人工核对');
  await expect(page.locator('.insights')).toContainText('建议版本 1.1.0');
  await page.locator('.insights').getByText('补齐权限').click();
  const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
  await modal.getByText('补齐权限').click();
  await expect(modal.locator('.scope-matrix__row')).toHaveCount(1);
  await expect(modal.locator('.scope-matrix__row')).toContainText('批量报价');
  await modal.getByRole('button', { name: '取消' }).click();
  await page.locator('.log-view').getByTitle('traffic:read').click();
  await expect(modal).toContainText('traffic:read');
  await modal.getByRole('button', { name: '取消' }).click();
  await page.getByPlaceholder('请求编号').fill('req-1');
  await page.getByRole('button', { name: '筛选', exact: true }).click();
  await expect.poll(() => queries.at(-1)?.get('request_id')).toBe('req-1');
  await expect(page.locator('.usage')).toContainText('42200');
  const file = page.waitForEvent('download');
  await page.getByText(/导出 CSV/).click();
  expect((await file).suggestedFilename()).toBe('api-usage-11.csv');
  expect(queries.at(-1)?.get('export')).toBe('1');
});

test('批量报价按商品选择镜像并保留前导零', async ({ page }) => {
  await mockClientApi(page);
  const root = '/api/v2/open/products';
  const op = {
    id: 'batch-product-quotes',
    method: 'GET',
    group: 'products',
    title: '批量获取商品报价',
    path: `${root}/batch-quotes`,
    example: { code: 0, data: { list: [] as unknown[] } },
    scope: 'batch_quotes:read',
    parameters: [
      { name: 'product_ids', type: 'string', location: 'query', required: true, example: '101,102' },
      { name: 'billing_cycle', type: 'string', location: 'query', required: true, example: 'monthly' },
      { name: 'config_by_product', type: 'object', location: 'query' },
    ],
  };
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          list: [{ id: 11, name: '报价', status: 'enabled', scopes: { batch_quotes: 'read', products: 'read' } }],
        },
      },
    }),
  );
  await page.route('**/api/v2/client/developer/**', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data:
          route.request().method() === 'POST'
            ? { ticket: 'debug.example' }
            : {
                release: 12,
                catalog: { detail: [op], groups: [{ id: 'products', title: '商品' }] },
                live: [root, op.path, `${root}/batch-purchase-options`],
              },
      },
    }),
  );
  const requests: string[] = [];
  await page.route('**/api/v2/open/**', (route) => {
    requests.push(route.request().url());
    expect(route.request().method()).toBe('GET');
    expect(route.request().headers().authorization).toBe('Bearer debug.example');
    return route.fulfill({
      json: {
        code: 0,
        data: {
          list: [101, 102].map((product_id) => ({
            product_id,
            available: true,
            config_options: [
              { key: 'os', name: '镜像', type: 'select', choices: [{ label: 'Debian 12', value: '0001' }] },
            ],
          })),
        },
      },
    });
  });
  await openApiCredentials(page, '/client/api-keys?tab=debug&operation=batch-product-quotes');
  const button = page.getByRole('button', { name: '加载可购配置' });
  await expect(button).toBeVisible();
  expect(requests).toHaveLength(0);
  await button.click();
  await page.locator('.options .product .arco-select').first().click();
  await page.getByText('Debian 12', { exact: true }).filter({ visible: true }).first().click();
  await expect(page.locator('.form-pane textarea').first()).toHaveValue('{"101":{"os":"0001"}}');
  expect(requests).toHaveLength(1);
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
});

test('分组查询、模板与复制只叠加选择，清空访问限制需确认', async ({ page }) => {
  await mockClientApi(page);
  const keys = [
    {
      id: 51,
      name: '目标密钥',
      status: 'enabled',
      scopes: { services: 'read' },
      expires_at: '2030-01-01 12:34:56',
      ip_allowlist: ['203.0.113.1'],
    },
    { id: 52, name: '来源密钥', status: 'enabled', scopes: { products: 'write', orders: 'write' } },
  ];
  await page.route('**/api/v2/client/api-keys', (route) => route.fulfill({ json: { code: 0, data: { list: keys } } }));
  const edits: unknown[] = [];
  await page.route('**/api/v2/client/api-keys/51', (route) => {
    edits.push(route.request().postDataJSON());
    return route.fulfill({ json: { code: 0, data: { key: keys[0] } } });
  });
  await page.route('**/api/v2/client/developer/catalog', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          catalog: {
            detail: [
              { method: 'GET', scope: 'products:read' },
              { method: 'POST', scope: 'orders:write' },
              { method: 'GET', scope: '' },
            ],
          },
        },
      },
    }),
  );
  await openApiCredentials(page);
  await page.getByRole('button', { name: '编辑', exact: true }).first().click();
  const modal = page.locator('.arco-modal').filter({ has: page.locator('.scope-matrix') });
  await expect(modal.locator('.scope-group')).toHaveCount(9);
  const goods = modal.locator('.scope-group').first();
  await goods.getByText('商品与报价', { exact: false }).click();
  await expect(goods.locator('.scope-matrix__row')).toHaveCount(0);
  await goods.getByText('商品与报价', { exact: false }).click();
  await goods.getByText('本组查询').click();
  await expect(goods.locator('input[value="read"]:checked')).toHaveCount(4);
  await modal.locator('.reuse summary').click();
  await modal.getByPlaceholder('模板名称').fill('测试模板');
  await modal.getByText('存为模板').click();
  await goods.getByText('清空本组').click();
  await expect(modal.getByText('已选 1', { exact: true })).toBeVisible();
  await modal.getByText('应用', { exact: true }).click();
  await expect(modal.getByText('已选 5', { exact: true })).toBeVisible();
  await modal.locator('.reuse .arco-select').click();
  await page.getByText('来源密钥 · #52', { exact: true }).last().click();
  await modal.getByText('复制权限', { exact: true }).click();
  await page.getByRole('button', { name: '添加权限', exact: true }).click();
  await expect(modal).toContainText('覆盖 2 个接口 · GET 1 / POST 1');
  await modal.locator('.changes summary').click();
  await expect(modal.locator('.changes')).toContainText('订单与账单');
  await modal.getByLabel(/IP 白名单/).fill('');
  const picker = modal.locator('.arco-picker');
  await picker.hover();
  await picker.locator('.arco-picker-clear-icon').click();
  await modal.getByRole('button', { name: '保存', exact: true }).click();
  const confirm = page.locator('.arco-modal').filter({ hasText: '确认清空设置' });
  await expect(confirm).toContainText('有效期 / IP 白名单');
  expect(edits).toHaveLength(0);
  await confirm.getByRole('button', { name: '确认清空', exact: true }).click();
  await expect(modal).toBeHidden();
  expect(edits).toEqual([
    {
      name: '目标密钥',
      ip_allowlist: [],
      expires_at: null,
      scopes: {
        services: 'read',
        products: 'read',
        catalog: 'read',
        coupons: 'read',
        batch_quotes: 'read',
        orders: 'write',
      },
    },
  ]);
});

test('资源选择与安全重放按密钥隔离，按需读取字段说明', async ({ page }) => {
  await mockClientApi(page);
  const keys = [11, 12].map((id) => ({
    id,
    name: `查询${id}`,
    status: 'enabled',
    scopes: { products: 'read', orders: 'read', services: 'read' },
  }));
  const ops = [
    ['products', 'product', '商品报价'],
    ['orders', 'invoice', '订单详情'],
    ['services', 'service', '实例详情'],
  ].map(([domain, field, title]) => ({
    id: field,
    group: domain,
    method: 'GET',
    title,
    path: `/api/v2/open/${domain}/{${field}}${field === 'product' ? '/quotes' : ''}`,
    scope: `${domain}:read`,
    example: { code: 0 },
    parameters: [
      { name: field, location: 'path', type: 'integer', required: true, example: 1 },
      ...(field === 'product' ? [{ name: 'config', location: 'query', type: 'object' }] : []),
    ],
  }));
  await page.route('**/api/v2/client/api-keys', (route) => route.fulfill({ json: { code: 0, data: { list: keys } } }));
  const tickets: string[] = [];
  await page.route('**/api/v2/client/developer/**', (route) => {
    if (route.request().method() === 'POST') {
      tickets.push(route.request().postDataJSON().path);
      return route.fulfill({ json: { code: 0, data: { ticket: `debug.test.${tickets.length}` } } });
    }
    return route.fulfill({
      json: {
        code: 0,
        data: {
          release: 12,
          catalog: { detail: ops, groups: [] },
          live: [
            ...ops.map((o) => o.path),
            '/api/v2/open/products/{product}/purchase-options',
            ...ops.map((o) => `/api/v2/open/${o.group}`),
          ],
        },
      },
    });
  });
  await page.route('**/api/v2/site/api-docs/root/reference/product', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          release: 12,
          operation: { id: 'product', fields: [{ name: 'amount', type: 'string', description: '应付总额' }] },
        },
      },
    }),
  );
  let calls = 0;
  await page.route('**/api/v2/open/**', (route) => {
    expect(route.request().method()).toBe('GET');
    expect(route.request().headers().authorization).toBe(`Bearer debug.test.${tickets.length}`);
    const url = new URL(route.request().url());
    if (url.pathname.endsWith('/purchase-options')) {
      return route.fulfill({
        json: {
          code: 0,
          data: {
            product_id: 42,
            config_options: [
              { name: '镜像', type: 'select', key: 'os', choices: [{ value: '0001', label: '测试镜像' }] },
            ],
          },
        },
      });
    }
    if (url.pathname.endsWith('/quotes')) {
      expect(url.searchParams.get('config[os]')).toBe('0001');
      calls++;
      return route.fulfill({
        headers: { 'Access-Control-Expose-Headers': 'X-Request-Id', 'X-Request-Id': `query-${calls}` },
        json: { code: 0, data: { quote_token: 'RESPONSE_ONLY', list: [{ requires_config: true }] } },
      });
    }
    return route.fulfill({ json: { code: 0, data: { list: [{ id: 42, name: '测试资源' }], total: 1 } } });
  });
  await openApiCredentials(page, '/client/api-keys?tab=debug&operation=product');
  const pane = page.locator('.form-pane');
  const library = pane.locator('.library');
  const pick = async (label: string) => {
    await pane.getByRole('button', { name: label }).click();
    await pane.locator('.options .arco-select').first().click();
    await page.getByText('42 · 测试资源', { exact: true }).last().click();
  };
  await expect(library).toBeVisible();
  expect(tickets).toHaveLength(0);
  await pick('选择商品');
  await pane.locator('.product .arco-select').click();
  await page.getByText('测试镜像', { exact: true }).last().click();
  await expect(pane.locator('textarea')).toHaveValue('{"os":"0001"}');
  await pane.getByText('发送真实查询').click();
  await expect(page.locator('.output')).toContainText('query-1');
  await expect(page.locator('.output')).toContainText('部分商品需要配置');
  await page.locator('.fields summary').click();
  await expect(page.locator('.fields')).toContainText('应付总额');
  await library.locator('summary').click();
  await library.getByText('保存常用参数', { exact: true }).click();
  await pane.getByLabel('product', { exact: true }).fill('88');
  await expect(pane.locator('textarea')).toHaveValue('');
  await library.getByText('重新查询').click();
  await expect(page.locator('.output')).toContainText('query-2');
  expect(tickets).toEqual([
    '/api/v2/open/products',
    '/api/v2/open/products/42/purchase-options',
    '/api/v2/open/products/42/quotes',
    '/api/v2/open/products/42/quotes',
  ]);
  const stored = await page.evaluate(() =>
    [...Object.entries(localStorage), ...Object.entries(sessionStorage)]
      .filter(([k]) => k.startsWith('open-api:'))
      .map(([, v]) => v)
      .join(''),
  );
  expect(stored).toContain('0001');
  expect(stored).not.toMatch(/RESPONSE_ONLY|debug\.test|quote_token/);
  await pane.locator('.arco-select').first().click();
  await page
    .getByText(/查询12 ·/)
    .last()
    .click();
  await expect(library.locator('article')).toHaveCount(0);
  await expect(pane.getByLabel('product', { exact: true })).toHaveValue('1');
  await page.locator('.op-list').getByText('订单详情', { exact: false }).click();
  await pick('选择订单');
  await expect(pane.getByLabel('invoice', { exact: true })).toHaveValue('42');
  await page.locator('.op-list').getByText('实例详情', { exact: false }).click();
  await pick('选择实例');
  await expect(pane.getByLabel('service', { exact: true })).toHaveValue('42');
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
});

test('API 监控按密钥和状态筛选，可定位异常并跳转调用日志', async ({ page }) => {
  await mockClientApi(page);
  await page.route('**/api/v2/client/api-keys', (route) =>
    route.fulfill({ json: { code: 0, data: { list: [{ id: 15, name: '报价工具', status: 'enabled' }] } } }),
  );
  const queries: URLSearchParams[] = [];
  await page.route('**/api/v2/client/api-keys/monitor**', (route) => {
    const query = new URL(route.request().url()).searchParams;
    queries.push(query);
    return route.fulfill({
      json: {
        code: 0,
        data: {
          summary: {
            calls: 10,
            failures: 1,
            avg_ms: 42,
            p95: 88,
            success_rate: 90,
            limited: 1,
            server_errors: 0,
            sample: 10,
            scope_calls: 10,
            sample_from: '2026-12-01 10:10:00',
          },
          alerts: [
            { id: 2, key_id: 15, time: '11:10:00', event: 'quotes_recovered' },
            { id: 1, key_id: 15, time: '11:01:00', event: 'quotes' },
          ],
          quotes: {
            items: 10,
            failed: 3,
            rate: 70,
            partial: 1,
            unavailable: 0,
            reasons: [{ reason: 'missing_config', calls: 1 }],
          },
          failed_routes: [{ route: 'GET /api/v2/open/products/{id}/quotes', calls: 2, failures: 1, elapsed: 50 }],
          trend: [
            { label: '10:00', calls: 9, failures: 0, elapsed: 405 },
            { label: '11:00', calls: 1, failures: 1, elapsed: 15 },
          ],
          users: [],
          keys: [{ id: 15, name: '报价工具', calls: 10, failures: 1 }],
          routes: [{ route: 'GET /api/v2/open/products', calls: 10, failures: 1, elapsed: 420 }],
          codes: [{ status: 429, business: 42900, calls: 1 }],
          recent: [
            {
              id: 1,
              key_id: 15,
              time: '2026-12-01 11:10:00',
              status: 429,
              method: 'GET',
              path: 'api/v2/open/products',
              ms: 15,
              request_id: 'test-monitor',
            },
          ],
        },
      },
    });
  });
  await page.route('**/api/v2/client/api-keys/15/usage-logs**', (route) =>
    route.fulfill({ json: { code: 0, data: { list: [], trend: [], total: 0 } } }),
  );
  await openApiCredentials(page);
  expect(queries).toHaveLength(0);
  await page.getByText('API 监控', { exact: true }).first().click();
  await expect(page).toHaveURL(/tab=monitor/);
  const panel = page.locator('.api-monitor');
  await expect(panel.locator('.totals')).toContainText('90%');
  await expect(panel.locator('.totals')).toContainText('88 ms');
  await expect(panel.locator('.quotes')).toContainText('70%');
  await expect(panel.locator('.quotes')).toContainText('缺少必填配置');
  await expect(panel.locator('.events')).toContainText('报价已恢复');
  await expect(panel.locator('.sample')).toContainText('10:10:00');
  await panel.getByRole('button', { name: '按失败次数' }).click();
  await expect(panel.locator('.routes')).toContainText('/products/{id}/quotes');
  await expect(panel).not.toContainText('用户排行');
  await expect(panel.locator('.recent')).toContainText('test-monitor');
  await panel.locator('.bars button').first().click();
  await expect(panel.locator('.legend')).toContainText('45 ms');
  await panel.getByText('近 7 天', { exact: true }).click();
  await panel.locator('.ranks button').click();
  await panel.locator('.breakdown button').click();
  await expect(panel.locator('.breakdown')).toContainText('降低并发');
  expect(queries.at(-1)?.get('status')).toBe('429');
  expect(queries.at(-1)?.get('key_id')).toBe('15');
  expect(queries.at(-1)?.get('days')).toBe('7');
  expect(queries.every((q) => !q.has('user_id'))).toBeTruthy();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBeTruthy();
  const logs = page.waitForRequest('**/api/v2/client/api-keys/15/usage-logs**');
  await panel.getByText('查看调用日志').click();
  await logs;
  await expect(page).toHaveURL(/tab=logs/);
});
