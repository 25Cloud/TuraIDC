import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 第三方登录入口（登录页）。
 *
 * 锁三件事：
 *  1. 后端下发渠道时按渠道渲染按钮，未下发时整块不出现（不能出现点了就报错的死按钮）；
 *  2. 图标必须是官方品牌图形（simple-icons 的 SVG path 或 TDesign 图标组件），
 *     不是手绘的字符/色块——用户明确要求用图标库或官方 SVG；
 *  3. 点击后向后端要跳转地址（前端不自己拼聚合服务 URL）。
 */

const PROVIDERS_WITH_TWO = {
  providers: [
    { provider: 'rainbow', channel: 'qq', label: 'QQ' },
    { provider: 'rainbow', channel: 'wx', label: '微信' },
  ],
  auto_register: false,
};

async function mockProviders(page: Page, payload: unknown) {
  await page.route('**/api/v2/client/auth/social/providers*', async (route: Route) => {
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: payload }),
    });
  });
}

test.describe('登录页第三方登录入口', () => {
  test('后端未下发渠道时整块不渲染', async ({ page }) => {
    await mockProviders(page, { providers: [], auto_register: false });

    await page.goto('/client/login');
    await expect(page.locator('.auth-shell')).toBeVisible();

    await expect(page.locator('.social-login')).toHaveCount(0);
  });

  test('按后端渠道渲染按钮且图标为品牌 SVG', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    await page.goto('/client/login');
    await expect(page.locator('.social-login')).toBeVisible();

    const buttons = page.locator('.social-login__button');
    await expect(buttons).toHaveCount(2);

    // 每个按钮里必须有一个品牌图形：simple-icons 的 svg 或图标库组件渲染出的 svg
    for (const channel of ['qq', 'wx']) {
      const button = page.locator(`.social-login__button[aria-label*="${channel === 'qq' ? 'QQ' : '微信'}"]`);
      await expect(button).toHaveCount(1);

      const svg = button.locator('svg');
      await expect(svg).toHaveCount(1);

      // 品牌 path 必须有实际图形数据，且带品牌色填充
      const pathInfo = await svg
        .locator('path')
        .first()
        .evaluate((el) => ({
          d: el.getAttribute('d') ?? '',
          fill: el.getAttribute('fill') ?? '',
        }));
      expect(pathInfo.d.length).toBeGreaterThan(20);
      expect(pathInfo.fill).toMatch(/^#[0-9A-F]{6}$/i);
    }
  });

  test('点击按钮向后端取跳转地址而不是自己拼 URL', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    let redirectRequested = false;
    await page.route('**/api/v2/client/auth/social/qq/redirect*', async (route: Route) => {
      redirectRequested = true;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: { redirect_url: 'https://example.invalid/stop-here', state: 's' },
        }),
      });
    });

    // 拦住真实跳转，避免测试进程离开页面
    await page.route('https://example.invalid/**', (route) => route.abort());

    await page.goto('/client/login');
    await page.locator('.social-login__button').first().click();

    await expect.poll(() => redirectRequested).toBe(true);
  });

  test('回调参数存在时向后端提交 code 与 state', async ({ page }) => {
    await mockProviders(page, PROVIDERS_WITH_TWO);

    let callbackPayload: Record<string, unknown> | null = null;
    await page.route('**/api/v2/client/auth/social/qq/callback*', async (route: Route) => {
      callbackPayload = route.request().postDataJSON() as Record<string, unknown>;
      await route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          code: 0,
          data: {
            bound: false,
            auto_register: false,
            channel: 'qq',
            nickname: '测试',
            avatar: '',
            social_uid: 'uid',
            login_token: null,
          },
        }),
      });
    });

    await page.goto('/client/login?type=qq&code=test-code&state=test-state');

    await expect.poll(() => callbackPayload).not.toBeNull();
    expect(callbackPayload!.code).toBe('test-code');
    expect(callbackPayload!.state).toBe('test-state');
  });
});
