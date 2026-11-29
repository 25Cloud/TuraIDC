import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 跨标签页登录态守卫的回归测试。
 *
 * 缺陷背景：令牌存在 Cookie 里、不在 localStorage，所以 `storage` 事件不会触发，
 * 多标签之间没有同步通道。在 A 标签登出后，切回 B 标签继续操作才会发现已被踢。
 * 守卫在切回标签时校验一次令牌，失效则 reload 交给路由守卫重新判定。
 *
 * 判据说明（关键）：
 * 守卫唯一的动作是 window.location.reload()，而 reload 的本质是「JS 上下文被销毁重建」。
 * 所以这里注入 window.__guardMarker，用「marker 是否存活」来判定是否真的 reload —— 这比
 * 监听 framenavigated 精确：客户端路由的 pushState 同样会触发导航事件，用它判定会把
 * 「路由跳转」误当成「页面刷新」（实测确实如此：令牌有效时用例曾误报）。
 *
 * 不使用 test.use({ channel })：它会强制新建 worker，且与 playwright.config.ts 里的
 * PW_E2E_CHANNEL 重复；本项目其余 spec 同样依赖环境变量。
 */

const ADMIN_LOGIN_PATH = '/admin/login';

declare global {
  interface Window {
    __guardMarker?: number;
  }
}

/** 预置令牌：session 驱动会在读取时把 localStorage 的旧值迁移成 Cookie */
async function seedToken(page: Page, token: string) {
  await page.addInitScript((value: string) => {
    window.localStorage.setItem('admin_token', value);
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  }, token);
}

/** 接管接口，避免真实请求导致页面骨架或报错 */
async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) {
      return reply({ admin: { id: 1, username: 'guard-check', nickname: '守卫验证', permissions: ['*'] } });
    }
    if (pathname.endsWith('/settings')) {
      return reply({ list: [], total: 0, page: 1, page_size: 100 });
    }
    return reply({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

/** 派发一次「切回标签」事件，并强制判定为可见 */
async function dispatchVisible(page: Page) {
  await page.evaluate(() => {
    Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
    Object.defineProperty(document, 'hidden', { configurable: true, get: () => false });
    document.dispatchEvent(new Event('visibilitychange'));
  });
}

/** 标记当前 JS 上下文；reload 后该标记必然消失 */
async function markContext(page: Page) {
  await page.evaluate(() => {
    window.__guardMarker = Date.now();
  });
}

/**
 * 标记是否仍然存活：true 表示页面没有被 reload。
 *
 * reload 的瞬间会销毁 JS 上下文，此时 page.evaluate 可能抛
 * "Execution context was destroyed"。这种情况不能直接当作「已刷新」——
 * 那会把任何一次偶发异常都变成「功能正常」的证据。所以这里重试，
 * 只有连续多次都读不到 marker，才判定上下文确实被重建。
 */
async function isContextAlive(page: Page): Promise<boolean> {
  for (let attempt = 0; attempt < 3; attempt += 1) {
    try {
      // 导航进行中等不到 load 状态属于预期内，忽略即可。
      // 这里刻意用 try/catch 而不是 .catch(() => undefined)：空箭头函数会触发
      // 「隐式 any 返回类型」的报错，且无法表达"忽略失败"这一意图。
      try {
        await page.waitForLoadState('domcontentloaded');
      } catch {
        // 忽略：页面正在导航中
      }

      return await page.evaluate((): boolean => typeof window.__guardMarker === 'number');
    } catch {
      await page.waitForTimeout(300);
    }
  }

  return false;
}

test('无令牌时切回标签会重新加载', async ({ page }) => {
  await seedToken(page, 'cross-tab-token');
  await mockAdminApi(page);

  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1200);

  // 模拟另一个标签登出：Cookie 与 localStorage 都要清，
  // 否则 session 驱动会把 localStorage 里的旧值迁移回 Cookie。
  await page.context().clearCookies();
  await page.evaluate(() => window.localStorage.clear());

  await markContext(page);
  await dispatchVisible(page);
  await page.waitForTimeout(2500);

  expect(await isContextAlive(page), '令牌被清除后切回标签应触发整页重新加载').toBe(false);
});

test('有令牌时切回标签不得重新加载', async ({ page }) => {
  await seedToken(page, 'cross-tab-token');
  await mockAdminApi(page);

  await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1200);

  await markContext(page);
  await dispatchVisible(page);
  await page.waitForTimeout(2000);

  expect(await isContextAlive(page), '令牌有效时切回标签不得刷新页面').toBe(true);
});

test('登录页切回标签不得重新加载（防刷新死循环）', async ({ page }) => {
  await mockAdminApi(page);

  await page.goto(ADMIN_LOGIN_PATH, { waitUntil: 'domcontentloaded' });
  await page.waitForTimeout(1200);

  await markContext(page);
  // 登录页没有令牌，若不排除该路径就会无限刷新
  await dispatchVisible(page);
  await page.waitForTimeout(2000);

  expect(await isContextAlive(page), '登录页无令牌时不得触发刷新，否则形成死循环').toBe(true);
});
