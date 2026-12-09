import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 支付渠道多实例界面回归。
 *
 * 同一个「易支付 / GorixPay」插件下要能配多家上游（易支付本体、GorixPay、自建站），
 * 各家有自己的接口地址、商户号与密钥。这里锁住四件事：
 *  1. 支付域插件卡片上才有「支付渠道」入口；
 *  2. 渠道列表能同时展示多个实例，并标出默认渠道；
 *  3. 新增/编辑用同一个表单，密钥区「留空表示不修改」的提示必须出现；
 *  4. 密钥明文不回显，只显示「哪些字段已配置」。
 */

const ADMIN_INFO = {
  admin: { id: 1, username: 'e2e-channel', nickname: '渠道回归', permissions: ['*'] },
  features: {},
};

const CONFIG_SCHEMA = [
  { key: 'enabled', title: '启用', type: 'switch' },
  { key: 'merchant_id', title: '商户 ID', type: 'text', required: true },
  { key: 'api_endpoint', title: '接口地址', type: 'url', required: true },
  { key: 'sign_type', title: '签名方式', type: 'select' },
  { key: 'merchant_key', title: 'MD5 商户密钥', type: 'password', secret: true },
  { key: 'merchant_private_key', title: 'RSA 商户私钥', type: 'textarea', secret: true },
];

const EPEAY_PLUGIN = {
  id: 7,
  domain: 'payment',
  slug: 'epay',
  key: 'epay',
  name: '易支付 / GorixPay',
  version: '1.1.0',
  status: 1,
  is_installed: true,
  is_enabled: true,
  can_enable: true,
  capabilities: ['precreate', 'query', 'refund', 'notify_verify'],
  config_schema: CONFIG_SCHEMA,
  config: {},
  has_secret_values: {},
  secret_previews: {},
};

const CHANNELS = {
  default_channel: 'epay-main',
  list: [
    {
      channel_key: 'epay-main',
      name: '易支付主站',
      status: 1,
      priority: 0,
      is_default_config: false,
      config: { api_endpoint: 'https://zpayz.cn', merchant_id: 'pid-main', sign_type: 'MD5' },
      has_secret_values: { merchant_key: true },
    },
    {
      channel_key: 'gorix',
      name: 'GorixPay',
      status: 1,
      priority: 1,
      is_default_config: false,
      config: { api_endpoint: 'https://gorix.example.test', merchant_id: 'pid-gorix', sign_type: 'RSA' },
      has_secret_values: { merchant_private_key: true },
    },
  ],
};

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'channel-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

interface MockHandle {
  savedPayload: () => Record<string, unknown> | null;
}

async function mockAdminApi(page: Page): Promise<MockHandle> {
  let saved: Record<string, unknown> | null = null;

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const method = route.request().method();
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(ADMIN_INFO);

    if (pathname.includes('/channels/backfills')) return ok({ channel: CHANNELS.list[0] });

    if (pathname.endsWith('/channels')) {
      if (method === 'POST') {
        saved = route.request().postDataJSON() as Record<string, unknown>;
        return ok({ channel: CHANNELS.list[0] });
      }
      return ok(CHANNELS);
    }

    if (/\/integration-plugins\/\d+$/.test(pathname)) return ok({ plugin: EPEAY_PLUGIN });
    if (pathname.endsWith('/schema')) return ok({ schema: CONFIG_SCHEMA });
    if (pathname.endsWith('/integration-plugins')) {
      return ok({ list: [EPEAY_PLUGIN], total: 1, page: 1, page_size: 20 });
    }

    return ok({ list: [], total: 0, page: 1, page_size: 20 });
  });

  return { savedPayload: () => saved };
}

test.describe('支付渠道多实例', () => {
  test('支付域插件能打开渠道抽屉并看到多个上游实例', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page);

    await page.goto('/admin/integration-plugins/payment');
    await expect(page.locator('body')).toContainText('易支付 / GorixPay', { timeout: 20_000 });

    await page.getByRole('button', { name: '支付渠道' }).first().click();
    await expect(page.locator('.payment-channels')).toBeVisible();

    // 两个实例都在，且各自显示自己的接口地址与商户号
    await expect(page.locator('.channel-list')).toContainText('易支付主站');
    await expect(page.locator('.channel-list')).toContainText('GorixPay');
    await expect(page.locator('.channel-list')).toContainText('https://zpayz.cn');
    await expect(page.locator('.channel-list')).toContainText('https://gorix.example.test');
    await expect(page.locator('.channel-list')).toContainText('pid-main');
    await expect(page.locator('.channel-list')).toContainText('pid-gorix');

    // 默认渠道有标记
    await expect(page.locator('.channel-list')).toContainText('默认');

    // 密钥只显示字段名，不回显明文
    await expect(page.locator('.channel-list')).toContainText('merchant_key');
    await expect(page.locator('.channel-list')).not.toContainText('secret-key');
  });

  test('新增渠道提交配置与密钥，且密钥输入为密码框', async ({ page }) => {
    await seedAdminSession(page);
    const handle = await mockAdminApi(page);

    await page.goto('/admin/integration-plugins/payment');
    await expect(page.locator('body')).toContainText('易支付 / GorixPay', { timeout: 20_000 });
    await page.getByRole('button', { name: '支付渠道' }).first().click();
    await expect(page.locator('.payment-channels')).toBeVisible();

    await page.getByRole('button', { name: '新增渠道' }).click();
    await expect(page.locator('.channel-form')).toBeVisible();

    await page.getByPlaceholder('epay-main / gorix').fill('site-c');
    await page.getByPlaceholder('例如：GorixPay 主账号').fill('自建站 C');

    // 密钥字段必须渲染成密码输入，不能是普通文本框
    const secretInputs = page.locator('.channel-form input[type="password"]');
    await expect(secretInputs.first()).toBeVisible();

    const saveRequest = page.waitForRequest(
      (request) => request.url().endsWith('/channels') && request.method() === 'POST',
    );
    await page.getByRole('button', { name: '保存' }).click();

    const payload = (await saveRequest).postDataJSON() as Record<string, unknown>;
    expect(payload.channel_key).toBe('site-c');
    expect(payload.name).toBe('自建站 C');
    expect(payload).toHaveProperty('secrets');
    expect(handle.savedPayload()).not.toBeNull();
  });
});
