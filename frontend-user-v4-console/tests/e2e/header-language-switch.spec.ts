import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 顶栏语言切换回归（用户控制台）。
 *
 * TDesign `t-dropdown` 的 click 回调给的是选项对象 `{ value, content, ... }`，
 * 不是裸字符串。此前 Header 直接 `String(dropdownItem)` 得到 '[object Object]'，
 * changeLocale 拿它不匹配任何 locale → 顶栏切换看起来没反应；
 * 而设置抽屉是 radio 直接传字符串，所以那边能用。
 */

async function mockConsoleShell(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.removeItem('turaidc-locale:console');
    window.localStorage.setItem('client_token', 'header-language-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({
        id: 1000,
        name: 'e2e用户',
        nickname: 'e2e用户',
        email: 'e2e@example.com',
        cash_balance: '0.00',
      });
    }
    if (url.pathname.endsWith('/dashboard')) {
      return respond({});
    }

    return respond({});
  });

  await page.route('**/api/v2/site/**', async (route) => {
    await route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) });
  });
}

test('顶栏语言菜单能真正切到 English（不是只画勾）', async ({ page }) => {
  await mockConsoleShell(page);
  await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });

  const trigger = page.getByRole('button', { name: '切换语言' });
  await expect(trigger).toBeVisible();
  await trigger.click();

  await page.locator('.t-dropdown__item', { hasText: 'English' }).click();

  await expect(page.locator('html')).toHaveAttribute('lang', 'en-US');
  const stored = await page.evaluate(() => window.localStorage.getItem('turaidc-locale:console'));
  expect(stored).toBe('en_US');

  await expect(page.getByRole('button', { name: 'Switch language' })).toBeVisible();
});
