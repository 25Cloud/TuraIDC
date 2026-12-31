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

const GATEWAYS = [
  { key: 'alipay', option_key: 'epay:alipay', name: '支付宝', label: '扫码支付', payment_type: 'alipay' },
  { key: 'wechat', option_key: 'epay:wxpay', name: '微信支付', label: '扫码支付', payment_type: 'wxpay' },
  { key: 'demo_pay', option_key: 'demo_pay', name: '测试网关', label: '通用渠道' },
];

async function mockRechargeApi(page: Page) {
  const state = {
    gateways: GATEWAYS,
    orders: [] as Record<string, unknown>[],
    statusRequests: 0,
    paid: false,
    expired: false,
    token: crypto.randomUUID(),
  };
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'pay-icons-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER_INFO);
    }
    if (url.pathname.endsWith('/notifications/unread-count')) {
      return respond({ count: 0 });
    }
    if (url.pathname.endsWith('/notifications/feed')) {
      return respond({ list: [], unread_count: 0 });
    }
    if (url.pathname.endsWith('/recharge/gateways')) {
      return respond({ list: state.gateways });
    }
    if (url.pathname.endsWith('/recharge') && route.request().method() === 'POST') {
      const order = route.request().postDataJSON();
      state.orders.push(order);
      return respond({
        payment_no: `PAY-TEST-${state.orders.length}`,
        amount: order.amount,
        qr_code: 'https://example.test/checkout',
        poll_token: state.token,
        poll_expires_at: new Date(Date.now() + (state.expired ? -60000 : 60000)).toISOString(),
      });
    }
    if (url.pathname.endsWith('/status')) {
      expect(url.searchParams.get('poll_token')).toBe(state.token);
      state.statusRequests++;
      return respond(state.paid ? { paid: true, balance: '18.08' } : { paid: false, status: 0 });
    }
    if (url.pathname.endsWith('/services')) {
      return respond({ list: [], total: 0, page: 1, page_size: 50 });
    }

    return respond({});
  });

  // 站点品牌配置不在 client 前缀下，单独拦截避免测试请求真实接口
  const respondSite = (route: Route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) });
  await page.route('**/api/v2/site/**', respondSite);
  return state;
}

test('桌面渠道使用品牌色和蓝色选框，切换渠道及取消确认均不下单', async ({ page }) => {
  const state = await mockRechargeApi(page);
  await page.goto('/client/recharge', { waitUntil: 'domcontentloaded' });
  const panel = page.locator('.recharge-panel');
  const alipay = panel.getByRole('button', { name: '支付宝' });
  const wechat = panel.getByRole('button', { name: '微信支付' });
  await expect(alipay).toHaveAttribute('aria-pressed', 'true');
  await expect(alipay).toHaveCSS('width', '160px');
  await expect(alipay).toHaveCSS('height', '32px');
  await expect(panel.locator('.amount-input')).toHaveCSS('width', '260px');
  await expect(alipay.locator('.pay-channel-tone--alipay')).toHaveCSS('color', 'rgb(22, 119, 255)');
  await expect(panel.locator('.pay-channel-tone--alipay')).toHaveCount(1);
  await expect(panel.locator('.pay-channel-tone--wechat')).toHaveCount(1);
  await wechat.click();
  await expect(wechat).toHaveAttribute('aria-pressed', 'true');
  await expect(wechat.locator('.pay-channel-tone--wechat')).toHaveCSS('color', 'rgb(7, 193, 96)');
  await expect(wechat).toHaveCSS('border-top-color', 'rgb(0, 82, 217)');
  await expect(wechat).toHaveCSS('color', 'rgb(0, 82, 217)');
  await expect(alipay).toHaveAttribute('aria-pressed', 'false');
  await expect(page.locator('.arco-modal:visible')).toHaveCount(0);
  await expect(page.locator('.payment-qr')).toHaveCount(0);

  const input = panel.getByLabel('充值金额');
  const submit = panel.getByRole('button', { name: '立即充值' });
  for (const value of ['', '0.99', '50000.01', '1.234', '1e3']) {
    await input.fill(value);
    await expect(submit).toBeDisabled();
  }
  for (const value of ['1', '50000', '18.08']) {
    await input.fill(value);
    await expect(submit).toBeEnabled();
  }
  await submit.click();
  const dialog = page.locator('.arco-modal:visible');
  await expect(dialog).toContainText('微信支付');
  await expect(dialog).toContainText('¥18.08');
  await dialog.getByText('再想想').click();
  await expect(dialog).toHaveCount(0);
  expect(state.orders).toEqual([]);

  await submit.click();
  await dialog.getByText('确认支付').click();
  await expect(panel.locator('.payment-qr')).toBeVisible();
  await expect(panel.getByText('PAY-TEST-1', { exact: true })).toBeVisible();
  await expect(submit).toHaveCount(0);
  await expect.poll(() => state.statusRequests).toBeGreaterThan(0);
  state.paid = true;
  await panel.getByRole('button', { name: '刷新状态' }).click();
  await expect(panel.getByText('充值成功', { exact: true })).toBeVisible();
  await expect(panel.locator('.balance-value')).toHaveText('18.08');
  await expect(panel.locator('.payment-qr')).toHaveCount(0);
  await panel.getByRole('button', { name: '继续充值' }).click();
  await expect(submit).toBeEnabled();
  expect(state.orders).toEqual([{ amount: 18.08, gateway: 'wechat', payment_type: 'wxpay' }]);
  await panel.getByRole('button', { name: '充值记录' }).click();
  await expect(page).toHaveURL(/\/client\/payments$/);
});

test('手机渠道保留品牌色，勾选说明后可直接充值及复制支付链接', async ({ page }) => {
  const state = await mockRechargeApi(page);
  await page.addInitScript(() => {
    Object.defineProperty(navigator, 'clipboard', {
      value: {
        writeText: async (text: string) => {
          document.body.dataset.copied = text;
        },
      },
    });
  });
  await page.setViewportSize({ width: 320, height: 800 });
  await page.goto('/client/recharge', { waitUntil: 'domcontentloaded' });
  const panel = page.locator('.recharge-panel');
  await expect(panel.locator('.pay-channel-tone--alipay')).toHaveCSS('color', 'rgb(22, 119, 255)');
  await expect(panel.locator('.pay-channel-tone--wechat')).toHaveCSS('color', 'rgb(7, 193, 96)');
  const wechat = panel.getByRole('button', { name: '微信支付' });
  await expect(wechat).toHaveCSS('height', '44px');
  await wechat.click();
  await panel.getByRole('button', { name: '¥500', exact: true }).click();
  const agreement = panel.getByText('我已了解充值说明');
  const submit = panel.getByRole('button', { name: '立即充值' });
  await agreement.click();
  await expect(submit).toBeDisabled();
  await agreement.click();
  await submit.click();
  await panel.getByRole('button', { name: '复制支付链接' }).click();
  await expect(page.locator('body')).toHaveAttribute('data-copied', 'https://example.test/checkout');
  expect(state.orders).toEqual([{ amount: 500, gateway: 'wechat', payment_type: 'wxpay' }]);
  expect(await panel.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
  await panel.getByLabel('充值金额').fill('41');
  await expect(panel.locator('.payment-result')).toHaveCount(0);
});

test('无渠道可重试，过期的支付单不展示二维码或重复下单', async ({ page }) => {
  const state = await mockRechargeApi(page);
  state.gateways = [];
  await page.goto('/client/recharge', { waitUntil: 'domcontentloaded' });
  const panel = page.locator('.recharge-panel');
  const submit = panel.getByRole('button', { name: '立即充值' });
  await expect(panel.getByRole('alert')).toContainText('暂无可用支付方式');
  await expect(submit).toBeDisabled();
  state.gateways = [GATEWAYS[2]];
  state.expired = true;
  await panel.getByRole('button', { name: '重新加载' }).click();
  await submit.click();
  await page.getByRole('button', { name: '确认支付' }).click();
  await expect(panel.getByText('已过期')).toBeVisible();
  await expect(panel.locator('.payment-qr')).toHaveCount(0);
  expect(state.statusRequests).toBe(0);
  expect(state.orders).toEqual([{ amount: 20, gateway: 'demo_pay' }]);
});

test('切换渠道后，迟到的旧单到账响应不会覆盖新单或卡住刷新', async ({ page }) => {
  const state = await mockRechargeApi(page);
  await page.setViewportSize({ width: 390, height: 844 });
  let release!: () => void;
  const pending = new Promise<void>((resolve) => {
    release = resolve;
  });
  await page.route('**/recharge/PAY-TEST-1/status**', async (route) => {
    await pending;
    await route.fulfill({ json: { code: 0, data: { paid: true, balance: '100' } } });
  });
  await page.goto('/client/recharge', { waitUntil: 'domcontentloaded' });
  const panel = page.locator('.recharge-panel');
  const submit = panel.getByRole('button', { name: '立即充值' });
  await panel.getByRole('button', { name: '微信支付' }).click();
  const requested = page.waitForRequest('**/recharge/PAY-TEST-1/status**');
  await submit.click();
  await requested;
  await panel.getByRole('button', { name: '测试网关' }).click();
  await submit.click();
  await expect(panel.getByText('PAY-TEST-2')).toBeVisible();
  const oldResponse = page.waitForResponse('**/recharge/PAY-TEST-1/status**');
  release();
  await oldResponse;
  await panel.getByRole('button', { name: '刷新状态' }).click();
  await expect.poll(() => state.statusRequests).toBeGreaterThanOrEqual(2);
  await expect(panel.getByText('PAY-TEST-2')).toBeVisible();
  await expect(panel.locator('.balance-value')).toHaveText('0.00');
  await expect(panel.locator('.payment-qr')).toBeVisible();
});
