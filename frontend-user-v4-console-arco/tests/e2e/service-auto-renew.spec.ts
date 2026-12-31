import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import type { ServiceAutoRenewal } from '../../src/types/client';

const serviceId = 4901;
const eligible: ServiceAutoRenewal = {
  available: true,
  reason: null,
  next_charge_date: '2026-12-02',
  estimated_amount: '49.00',
  fulfillment: null,
};

async function mockService(page: Page, renewal: ServiceAutoRenewal, enabled = 0) {
  await page.addInitScript(() => {
    document.cookie = 'client_token=mock-console-session; path=/';
    document.cookie = `client_last_active_at=${Date.now()}; path=/`;
  });
  const writes: number[] = [];
  // 只拦截真实 API，避免把 Vite 的 /src/api/*.ts 模块当成 JSON 响应。
  await page.route('**/api/v2/**', async (route) => {
    const request = route.request();
    const path = new URL(request.url()).pathname;
    const headers = {
      'access-control-allow-origin': new URL(page.url()).origin,
      'access-control-allow-methods': 'GET, PUT, OPTIONS',
      'access-control-allow-headers':
        request.headers()['access-control-request-headers'] || 'authorization, content-type, x-locale',
      'access-control-allow-credentials': 'true',
    };
    if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
    const respond = (data: unknown) => route.fulfill({ headers, json: { code: 0, data } });
    if (path.endsWith('/auth/info')) return respond({ id: 1, nickname: '续费测试', cash_balance: '100.00' });
    if (path.endsWith(`/services/${serviceId}/renewals/auto`)) {
      expect(request.method()).toBe('PUT');
      enabled = request.postDataJSON().auto_renew;
      writes.push(enabled);
      return respond({ auto_renew: enabled, auto_renewal: renewal });
    }
    if (path.endsWith(`/services/${serviceId}`)) {
      return respond({
        service: {
          id: serviceId,
          name: '续费测试实例',
          status: 1,
          product: { id: 1, type: 'vps' },
          billing_cycle: renewal.reason === 'cycle' ? 'ontrial' : 'monthly',
          auto_renew: enabled,
          auto_renewal: renewal,
          actions: {},
        },
      });
    }
    return respond({});
  });
  await page.goto(`/client/services/${serviceId}`, { waitUntil: 'domcontentloaded' });
  return writes;
}

test('可续费实例显示预计日期和金额，键盘开启后使用服务端状态', async ({ page }) => {
  const writes = await mockService(page, eligible);
  const control = page.getByRole('switch', { name: '自动续费' });
  await expect(page.getByText('开启后预计 2026-12-02 · ¥49.00')).toBeVisible();
  await control.press('Space');
  await expect(control).toHaveAttribute('aria-checked', 'true');
  await expect(page.getByText('预计 2026-12-02 扣款 ¥49.00')).toBeVisible();
  expect(writes).toEqual([1]);
});

test('试用实例不能开启自动续费，移动端可见原因', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 });
  const writes = await mockService(page, {
    ...eligible,
    available: false,
    reason: 'cycle',
    next_charge_date: null,
    estimated_amount: null,
  });
  await expect(page.getByRole('switch', { name: '自动续费' })).toBeDisabled();
  await expect(page.getByText('当前计费周期不支持自动续费')).toBeVisible();
  await expect(page.locator('.service-console').getByRole('button', { name: /^续费|立即续费/ })).toHaveCount(0);
  expect(writes).toEqual([]);
});

test('已有续费待人工核实且不可续时，仍可关闭原开关', async ({ page }) => {
  const writes = await mockService(
    page,
    {
      ...eligible,
      available: false,
      reason: 'upstream',
      next_charge_date: null,
      estimated_amount: null,
      fulfillment: 'review',
    },
    1,
  );
  const control = page.getByRole('switch', { name: '自动续费' });
  await expect(page.getByText('续费未完成，待人工核实')).toBeVisible();
  await control.click();
  await expect(control).toHaveAttribute('aria-checked', 'false');
  await expect(control).toBeDisabled();
  expect(writes).toEqual([0]);
});
