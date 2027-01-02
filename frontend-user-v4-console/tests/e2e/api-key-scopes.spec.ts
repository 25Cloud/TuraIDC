import type { Locator, Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 开放接口密钥 20 域权限矩阵回归。
 *
 * 目录真源是后端 ApiKeyService::SCOPE_DOMAINS：
 * - 基础业务 5 域：read / write 均可用；
 * - 自动化只读 7 域：只允许 none / read；
 * - 自动化写 8 域：只允许 none / write（按钮文案「允许操作」）。
 *
 * 覆盖创建提交、编辑回显不丢自动化域、列表标签展示与窄屏不溢出。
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

type ScopeLevel = 'read' | 'write';
type JsonObject = Record<string, unknown>;

/** 20 个权限域各取一个合法级别，用于校验完整目录的提交与回显 */
const ALL_SCOPES: Record<string, ScopeLevel> = {
  products: 'read',
  orders: 'write',
  services: 'read',
  finance: 'write',
  tickets: 'write',
  batch_status: 'read',
  batches: 'read',
  webhooks: 'read',
  deliveries: 'read',
  notifications: 'read',
  security_groups: 'read',
  snapshot_policies: 'read',
  batch_power: 'write',
  batch_auto_renew: 'write',
  batch_renew_order: 'write',
  batch_cancel: 'write',
  webhook_manage: 'write',
  webhook_retry: 'write',
  security_group_manage: 'write',
  snapshot_policy_manage: 'write',
};

interface ScopeCase {
  key: string;
  label: string;
  options: string[];
  checked: string;
}

const SCOPE_CASES: ScopeCase[] = [
  { key: 'products', label: '商品目录', options: ['无', '只读', '读写'], checked: '只读' },
  { key: 'orders', label: '订单与账单', options: ['无', '只读', '读写'], checked: '读写' },
  { key: 'services', label: '实例', options: ['无', '只读', '读写'], checked: '只读' },
  { key: 'finance', label: '余额与财务', options: ['无', '只读', '读写'], checked: '读写' },
  { key: 'tickets', label: '工单与售后', options: ['无', '只读', '读写'], checked: '读写' },
  { key: 'batch_status', label: '批量查询实例状态', options: ['无', '只读'], checked: '只读' },
  { key: 'batches', label: '批量任务与结果', options: ['无', '只读'], checked: '只读' },
  { key: 'webhooks', label: 'Webhook 订阅查询', options: ['无', '只读'], checked: '只读' },
  { key: 'deliveries', label: 'Webhook 投递记录', options: ['无', '只读'], checked: '只读' },
  { key: 'notifications', label: '消息通知与未读数', options: ['无', '只读'], checked: '只读' },
  { key: 'security_groups', label: '安全组与规则查询', options: ['无', '只读'], checked: '只读' },
  { key: 'snapshot_policies', label: '快照策略查询', options: ['无', '只读'], checked: '只读' },
  { key: 'batch_power', label: '批量电源操作', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'batch_auto_renew', label: '批量设置自动续费', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'batch_renew_order', label: '批量创建续费账单', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'batch_cancel', label: '取消待执行任务', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'webhook_manage', label: '管理 Webhook 订阅', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'webhook_retry', label: '重试 Webhook 投递', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'security_group_manage', label: '管理安全组与规则', options: ['无', '允许操作'], checked: '允许操作' },
  { key: 'snapshot_policy_manage', label: '管理快照策略', options: ['无', '允许操作'], checked: '允许操作' },
];

const EXISTING_KEY: JsonObject = {
  id: 7,
  name: '自动化对接密钥',
  key_prefix: 'tura_auto',
  secret_last4: '9a7f',
  scopes: { ...ALL_SCOPES },
  expires_at: null,
  ip_allowlist: [],
  status: 'enabled',
  last_used_at: null,
  created_at: '2027-01-01 09:00:00',
};

async function mockApi(page: Page, options: { keys?: JsonObject[] } = {}) {
  const creates: JsonObject[] = [];
  const updates: Array<{ id: string; body: JsonObject }> = [];
  let list = [...(options.keys ?? [])];

  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'api-key-scopes-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return respond(USER_INFO);
    if (url.pathname.endsWith('/auth/notification-preferences')) return respond({});
    if (url.pathname.endsWith('/api-keys') && method === 'GET') return respond({ list });
    if (url.pathname.endsWith('/api-keys') && method === 'POST') {
      const body = route.request().postDataJSON() as JsonObject;
      creates.push(body);
      const created: JsonObject = {
        id: 100,
        name: body.name,
        scopes: body.scopes,
        status: 'enabled',
        key_prefix: 'tura_new',
        secret_last4: '1234',
        expires_at: null,
        ip_allowlist: [],
        last_used_at: null,
      };
      list = [...list, created];
      return respond({
        key: created,
        secret: 'sk_live_test_secret_1234567890',
        secret_warning: '完整密钥仅显示这一次',
      });
    }
    const updateMatch = url.pathname.match(/\/api-keys\/(\d+)$/);
    if (updateMatch && method === 'PUT') {
      const id = updateMatch[1];
      const body = route.request().postDataJSON() as JsonObject;
      updates.push({ id, body });
      const index = list.findIndex((item) => String(item.id) === id);
      if (index >= 0) list[index] = { ...list[index], ...body };
      return respond({ key: index >= 0 ? list[index] : null });
    }

    return respond({});
  });

  return { creates, updates };
}

async function openApiKeys(page: Page) {
  await page.goto('/client/api-keys', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.api-key-hero__title')).toHaveText('API 凭据');
}

async function openCreateDialog(page: Page) {
  await page.getByRole('button', { name: '创建密钥' }).click();
  const dialog = page.locator('.t-dialog.api-key-dialog');
  await expect(dialog).toBeVisible();
  await expect(dialog.locator('.t-dialog__header')).toContainText('创建 API 密钥');
  return dialog;
}

function scopeRow(dialog: Locator, key: string) {
  return dialog.locator(`.scope-matrix__row[data-scope="${key}"]`);
}

test.describe('开放接口密钥 · 20 域权限矩阵', () => {
  test('创建弹窗展示 20 域与分组，只读域无写选项、只写域无读选项', async ({ page }) => {
    await mockApi(page);
    await openApiKeys(page);
    const dialog = await openCreateDialog(page);

    await expect(dialog.locator('.scope-matrix__row')).toHaveCount(20);
    await expect(dialog.locator('.scope-matrix__group')).toHaveCount(3);
    await expect(dialog.locator('.scope-matrix__group-title')).toHaveText([
      '基础业务',
      '自动化 · 只读查询',
      '自动化 · 操作授权',
    ]);

    for (const item of SCOPE_CASES) {
      const row = scopeRow(dialog, item.key);
      await expect(row).toHaveCount(1);
      await expect(row.locator('.scope-matrix__label')).toHaveText(item.label);
      const texts = (await row.locator('.t-radio-button').allInnerTexts()).map((text) => text.trim());
      expect(texts, item.key).toEqual(item.options);
    }

    // 明确断言任务点名的四个自动化域：只读域无「读写/允许操作」，只写域无「只读」
    const readOnlyRow = scopeRow(dialog, 'batch_status');
    await expect(readOnlyRow.getByText('只读', { exact: true })).toBeVisible();
    await expect(readOnlyRow.getByText('读写', { exact: true })).toHaveCount(0);
    await expect(readOnlyRow.getByText('允许操作', { exact: true })).toHaveCount(0);

    const writeOnlyRow = scopeRow(dialog, 'batch_power');
    await expect(writeOnlyRow.getByText('允许操作', { exact: true })).toBeVisible();
    await expect(writeOnlyRow.getByText('只读', { exact: true })).toHaveCount(0);
    await expect(writeOnlyRow.getByText('读写', { exact: true })).toHaveCount(0);

    const securityGroupsRow = scopeRow(dialog, 'security_groups');
    await expect(securityGroupsRow.getByText('只读', { exact: true })).toBeVisible();
    await expect(securityGroupsRow.getByText('读写', { exact: true })).toHaveCount(0);

    const securityGroupManageRow = scopeRow(dialog, 'security_group_manage');
    await expect(securityGroupManageRow.getByText('允许操作', { exact: true })).toBeVisible();
    await expect(securityGroupManageRow.getByText('只读', { exact: true })).toHaveCount(0);
  });

  test('勾选旧 5 域与自动化域创建，POST scopes 提交全部非 none 的 20 域且级别正确', async ({ page }) => {
    const mock = await mockApi(page);
    await openApiKeys(page);
    const dialog = await openCreateDialog(page);

    await dialog.locator('.t-form__item', { hasText: '密钥名称' }).locator('input').fill('自动化对接密钥');
    for (const item of SCOPE_CASES) {
      await scopeRow(dialog, item.key).locator('.t-radio-button', { hasText: item.checked }).click();
    }

    await dialog.getByRole('button', { name: '保存' }).click();
    await expect.poll(() => mock.creates.length).toBe(1);

    expect(mock.creates[0]).toMatchObject({
      name: '自动化对接密钥',
      scopes: ALL_SCOPES,
    });
    expect(Object.keys(mock.creates[0].scopes as Record<string, unknown>)).toHaveLength(20);
    // 保存成功进入一次性密钥弹窗
    await expect(page.locator('.t-dialog', { hasText: '密钥创建成功' })).toBeVisible();
    await expect(page.getByText('sk_live_test_secret_1234567890')).toBeVisible();
  });

  test('编辑已有密钥回显 20 域，保存不丢自动化域并只提交非 none 项', async ({ page }) => {
    const mock = await mockApi(page, { keys: [EXISTING_KEY] });
    await openApiKeys(page);

    // 列表 scopesDisplay：自动化域标签与级别可见（只读域只读，只写域允许操作）
    const table = page.locator('.record-table');
    await expect(table).toBeVisible();
    for (const text of [
      '商品目录 · 只读',
      '订单与账单 · 读写',
      '批量查询实例状态 · 只读',
      '批量任务与结果 · 只读',
      'Webhook 投递记录 · 只读',
      '消息通知与未读数 · 只读',
      '安全组与规则查询 · 只读',
      '快照策略查询 · 只读',
      '批量电源操作 · 允许操作',
      '重试 Webhook 投递 · 允许操作',
      '管理安全组与规则 · 允许操作',
      '管理快照策略 · 允许操作',
    ]) {
      await expect(table.getByText(text, { exact: true })).toBeVisible();
    }

    await table.getByRole('button', { name: '编辑' }).first().click();
    const dialog = page.locator('.t-dialog.api-key-dialog');
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('.t-dialog__header')).toContainText('编辑 API 密钥');
    await expect(dialog.locator('.scope-matrix__row')).toHaveCount(20);

    for (const item of SCOPE_CASES) {
      await expect(scopeRow(dialog, item.key).locator('.t-radio-button.t-is-checked')).toHaveText(item.checked);
    }

    // 修改两个域，其余 18 域的自动化权限必须原样保留
    await scopeRow(dialog, 'tickets').locator('.t-radio-button', { hasText: '只读' }).click();
    await scopeRow(dialog, 'deliveries').locator('.t-radio-button', { hasText: '无' }).click();
    await dialog.getByRole('button', { name: '保存' }).click();

    await expect.poll(() => mock.updates.length).toBe(1);
    expect(mock.updates[0].id).toBe('7');
    const expectedScopes: Record<string, ScopeLevel> = { ...ALL_SCOPES, tickets: 'read' };
    delete expectedScopes.deliveries;
    expect(mock.updates[0].body.scopes).toEqual(expectedScopes);
  });

  test('窄屏下权限矩阵不产生横向溢出', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await mockApi(page);
    await openApiKeys(page);
    const dialog = await openCreateDialog(page);
    await expect(dialog.locator('.scope-matrix__row')).toHaveCount(20);
    // 弹窗打开有缩放过渡；等动画结束再量边界，否则 dialog 与行在不同缩放时刻取样会误判溢出。
    await dialog.evaluate((el) =>
      Promise.all(
        el.getAnimations({ subtree: true }).map((animation) => animation.finished.catch((): undefined => undefined)),
      ),
    );

    const body = dialog.locator('.t-dialog__body');
    const metrics = await body.evaluate((el) => ({ clientWidth: el.clientWidth, scrollWidth: el.scrollWidth }));
    expect(metrics.scrollWidth).toBeLessThanOrEqual(metrics.clientWidth + 1);

    const dialogBox = await dialog.boundingBox();
    const viewport = page.viewportSize();
    expect(dialogBox).not.toBeNull();
    expect(viewport).not.toBeNull();
    if (dialogBox && viewport) {
      expect(dialogBox.x).toBeGreaterThanOrEqual(0);
      expect(dialogBox.x + dialogBox.width).toBeLessThanOrEqual(viewport.width + 0.5);
      for (const key of ['batch_power', 'security_group_manage', 'snapshot_policy_manage', 'tickets']) {
        const rowBox = await scopeRow(dialog, key).boundingBox();
        expect(rowBox, key).not.toBeNull();
        if (rowBox) {
          expect(rowBox.x).toBeGreaterThanOrEqual(dialogBox.x);
          expect(rowBox.x + rowBox.width).toBeLessThanOrEqual(dialogBox.x + dialogBox.width + 0.5);
        }
      }
    }
  });
});
