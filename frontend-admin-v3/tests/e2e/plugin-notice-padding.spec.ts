import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 插件配置抽屉里的提示条（t-alert）上下留白必须对称。
 *
 * 曾经的 bug：`.plugin-config-form > :first-child` 把 padding-top 归零，
 * 本意是给分节标题去上边框，却误伤了第一个 notice —— 提示条内边距是
 * 14px 上下对称，被抹掉上侧后文字紧贴上边框、下侧仍留 14px，
 * 看起来像「文字被裁掉一截」。用户反馈的就是这个观感。
 */
test.describe('插件配置提示条留白', () => {
  async function openPluginConfig(page: Page) {
    await page.addInitScript(() => {
      window.localStorage.setItem('admin_token', 'notice-pad-e2e-token');
      window.localStorage.setItem('admin_last_active_at', String(Date.now()));
    });

    const adminInfo = {
      admin: { id: 1, username: 'e2e-notice-pad', nickname: '留白回归', permissions: ['*'] },
      features: {},
    };

    // 提示条必须是表单的第一个子元素：这正是被误伤的布局条件。
    // 注意接口字段名是 schema（不是 fields），见 api/admin/plugins.ts 的 normalize。
    const schema = {
      schema: [
        {
          key: 'first_notice',
          title: '配置说明',
          type: 'notice',
          theme: 'info',
          content:
            '这是一段足够长的提示文本，用来撑出多行，从而让上下留白是否对称能够被测量出来。再补一句确保它确实换行。',
        },
        { key: 'enabled', title: '启用', type: 'switch', value: false },
      ],
    };

    const plugin = {
      id: 601,
      domain: 'payment',
      slug: 'epay',
      plugin_key: 'epay',
      name: '易支付 / GorixPay',
      version: '1.2.0',
      is_installed: true,
      is_enabled: false,
      status: 0,
      capabilities: [] as string[],
      installed_at: '2026-09-13 22:23:10',
    };

    await page.route('**/api/v2/admin/**', async (route) => {
      const pathname = new URL(route.request().url()).pathname;
      const ok = (data: unknown) =>
        route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

      if (pathname.endsWith('/auth/info')) return ok(adminInfo);
      if (/integration-plugins\/\d+\/schema/.test(pathname)) return ok(schema);
      if (/integration-plugins\/\d+$/.test(pathname)) return ok({ plugin, config: {} });
      if (pathname.includes('integration-plugins')) {
        return ok({ list: [plugin], total: 1, page: 1, page_size: 50 });
      }
      return ok({ list: [], total: 0, page: 1, page_size: 20 });
    });

    await page.goto('/admin/integration-plugins/payment');
    await expect(page.locator('.plugin-card').first()).toBeVisible({ timeout: 20_000 });
    await page.locator('.plugin-card').first().locator('button', { hasText: '管理' }).first().click();
    await expect(page.locator('.plugin-config-form')).toBeVisible({ timeout: 20_000 });
  }

  test('作为首个元素的提示条上下留白对称', async ({ page }) => {
    await openPluginConfig(page);

    const metrics = await page.evaluate(() => {
      const form = document.querySelector('.plugin-config-form') as HTMLElement | null;
      if (!form) return null;

      // 取表单里的提示条；优先取作为首个子元素的那条（那是被误伤的位置）
      const alerts = Array.from(form.querySelectorAll('.t-alert')) as HTMLElement[];
      if (!alerts.length) return null;

      const firstChild = form.firstElementChild as HTMLElement | null;
      const alert = firstChild && firstChild.classList.contains('t-alert') ? firstChild : alerts[0];

      const content = alert.querySelector('.t-alert__content') as HTMLElement | null;
      const rect = alert.getBoundingClientRect();
      const contentRect = (content ?? alert).getBoundingClientRect();
      const cs = getComputedStyle(alert);

      return {
        isFirstChild: alert === firstChild,
        firstChildClass: firstChild?.className ?? '',
        paddingTop: Math.round(Number.parseFloat(cs.paddingTop)),
        paddingBottom: Math.round(Number.parseFloat(cs.paddingBottom)),
        contentInsetTop: Math.round(contentRect.top - rect.top),
        contentInsetBottom: Math.round(rect.bottom - contentRect.bottom),
      };
    });

    expect(metrics).not.toBeNull();
    // 上内边距不能被抹成 0
    expect(metrics!.paddingTop).toBeGreaterThan(0);
    // 上下内边距对称（差 1px 以内）
    expect(Math.abs(metrics!.paddingTop - metrics!.paddingBottom)).toBeLessThanOrEqual(1);
    // 文本到上下沿的实际距离也要对称
    expect(Math.abs(metrics!.contentInsetTop - metrics!.contentInsetBottom)).toBeLessThanOrEqual(2);
  });
});
