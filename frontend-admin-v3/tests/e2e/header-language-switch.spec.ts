import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 顶栏语言切换回归（管理端）。
 *
 * TDesign `t-dropdown` 的 click 回调给的是选项对象 `{ value, content, ... }`，
 * 不是裸字符串。此前 Header 直接 `String(dropdownItem)` 得到 '[object Object]'，
 * changeLocale 拿它不匹配任何 locale → 顶栏切换看起来没反应；
 * 而设置抽屉是 radio 直接传字符串，所以那边能用。
 */

async function mockAdminShell(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.removeItem('turaidc-locale:admin');
    window.localStorage.setItem('admin_token', 'header-language-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/site/config**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });

  await page.route('**/api/v2/admin/**', async (route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'lang-test', nickname: 'lang-test', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/dashboard') || url.pathname.includes('/dashboard/')) {
      return respond({});
    }

    return respond({ list: [], total: 0 });
  });
}

test('顶栏语言菜单能真正切到 English（不是只画勾）', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '顶栏语言菜单位于桌面顶栏');

  await mockAdminShell(page);
  await page.goto('/admin', { waitUntil: 'domcontentloaded' });

  const trigger = page.getByRole('button', { name: '切换语言' });
  await expect(trigger).toBeVisible();
  await trigger.click();

  await page.locator('.t-dropdown__item', { hasText: 'English' }).click();

  await expect(page.locator('html')).toHaveAttribute('lang', 'en-US');
  const stored = await page.evaluate(() => window.localStorage.getItem('turaidc-locale:admin'));
  expect(stored).toBe('en_US');

  // 切换后顶栏按钮的无障碍名称也跟随新语言（界面真的重渲染了）
  await expect(page.getByRole('button', { name: 'Switch language' })).toBeVisible();
});
