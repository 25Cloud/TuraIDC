import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 集成与自动化 → 插件页：切换 tab 时不整块闪加载态。
 *
 * 回归场景：原实现每次切域都会把整页内容替换成 <t-loading>，等接口返回再换回列表，
 * 表现为切换瞬间整个内容区闪一下。修复后按域缓存列表并后台预热，切换时：
 *  1) 首屏加载完成后不再出现整块 `.plugins-state` 加载块；
 *  2) 已缓存域切换立即显示目标域插件；
 *  3) 未命中缓存的域（慢接口）切换期间保留上一域内容，不出现空白/加载块，返回后再替换。
 */

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'plugin-tab-no-flash-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

function plugin(domain: string, id: number, name: string): Record<string, unknown> {
  return {
    id,
    domain,
    slug: `${domain}-${id}`,
    key: `${domain}-${id}`,
    name,
    version: '1.0.0',
    is_installed: true,
    is_enabled: false,
    latest_runtime_log: null,
  };
}

test('插件页：切换 tab 不出现整块加载闪烁，且慢域保留上一域内容', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端内容区与缓存时序更稳定');

  await seedAdminSession(page);

  let releaseMail: (() => void) | null = null;

  await page.route('**/api/v2/admin/**', async (route) => {
    const url = new URL(route.request().url());
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return reply({
        admin: { id: 1, username: 'tab-check', nickname: 'tab-check', permissions: ['*'] },
        features: {},
      });
    }

    if (url.pathname.endsWith('/integration-plugins')) {
      const domain = url.searchParams.get('domain') || 'captcha';

      // mail 域响应挂起，模拟慢接口；其余域立即返回
      if (domain === 'mail') {
        await new Promise<void>((resolve) => {
          releaseMail = resolve;
        });
      }

      const data: Record<string, unknown[]> = {
        captcha: [plugin('captcha', 201, '极验行为验证')],
        payment: [plugin('payment', 301, '支付宝')],
        mail: [plugin('mail', 401, 'SMTP 邮件')],
      };

      return reply({ list: data[domain] || [], total: (data[domain] || []).length });
    }

    if (url.pathname.endsWith('/settings')) {
      return reply({ list: [], total: 0 });
    }

    return reply({ list: [], total: 0, page: 1, page_size: 20 });
  });

  await page.goto('/admin/integration-plugins/captcha', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.plugin-card')).toHaveCount(1, { timeout: 15000 });
  await expect(page.locator('.plugin-card').first()).toContainText('极验行为验证');
  await expect(page.locator('.plugins-state')).toHaveCount(0);

  // 切到已缓存的支付域：整块加载块不应出现，卡片直接换成支付域
  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '支付渠道' }).click();
  await expect(page).toHaveURL(/\/admin\/integration-plugins\/payment$/);
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝', { timeout: 10000 });
  await expect(page.locator('.plugins-state')).toHaveCount(0);

  // 切到慢接口的邮件域：等待期间仍保留支付域内容，不出现空白加载块
  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '邮件发送' }).click();
  await page.waitForTimeout(300);
  await expect(page.locator('.plugins-state')).toHaveCount(0);
  await expect(page.locator('.plugin-card')).toHaveCount(1);
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝');

  // 放行慢接口，数据到达后替换为邮件域
  releaseMail?.();
  await expect(page.locator('.plugin-card').first()).toContainText('SMTP 邮件', { timeout: 10000 });
  await expect(page.locator('.plugins-state')).toHaveCount(0);
});
