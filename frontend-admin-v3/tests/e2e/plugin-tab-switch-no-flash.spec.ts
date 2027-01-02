import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 集成与自动化 → 插件页：切换 tab 时不整块闪加载态。
 *
 * 回归场景：原实现每次切域都会把整页内容替换成 <t-loading>，等接口返回再换回列表，
 * 表现为切换瞬间整个内容区闪一下。修复后按域缓存列表并后台预热，切换时：
 *  1) 首屏加载完成后不再出现整块 `.plugins-state` 加载块；
 *  2) 已缓存域切换立即显示目标域插件，刷新请求未返回时也不显示刷新遮罩；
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

const DOMAIN_DATA: Record<string, Array<Record<string, unknown>>> = {
  captcha: [plugin('captcha', 201, '极验行为验证')],
  payment: [plugin('payment', 301, '支付宝')],
  mail: [plugin('mail', 401, 'SMTP 邮件')],
};

function replyWith(route: import('@playwright/test').Route, data: unknown) {
  return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });
}

type PluginsInterceptor = (route: import('@playwright/test').Route, domain: string) => Promise<boolean> | boolean;

function mockAdminApi(page: Page, onPlugins?: PluginsInterceptor) {
  return page.route('**/api/v2/admin/**', async (route) => {
    const url = new URL(route.request().url());

    if (url.pathname.endsWith('/auth/info')) {
      return replyWith(route, {
        admin: { id: 1, username: 'tab-check', nickname: 'tab-check', permissions: ['*'] },
        features: {},
      });
    }

    if (url.pathname.endsWith('/integration-plugins')) {
      const domain = url.searchParams.get('domain') || 'captcha';
      if (onPlugins && (await onPlugins(route, domain))) return;
      const list = DOMAIN_DATA[domain] || [];
      return replyWith(route, { list, total: list.length });
    }

    if (url.pathname.endsWith('/settings')) {
      return replyWith(route, { list: [], total: 0 });
    }

    return replyWith(route, { list: [], total: 0, page: 1, page_size: 20 });
  });
}

test('插件页：切换 tab 不出现整块加载闪烁，且慢域保留上一域内容', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端内容区与缓存时序更稳定');

  await seedAdminSession(page);

  let paymentCalls = 0;
  let paymentFirstDone = false;
  let releasePayment: (() => void) | null = null;
  const mailReleases: Array<() => void> = [];

  await mockAdminApi(page, async (_route, domain) => {
    // mail 域响应挂起，模拟慢接口
    if (domain === 'mail') {
      await new Promise<void>((resolve) => {
        mailReleases.push(resolve);
      });
    }

    if (domain === 'payment') {
      paymentCalls += 1;
      // 第 1 次是首屏预热（立即返回）；第 2 次是切到支付域触发的刷新（挂起，模拟慢刷新）
      if (paymentCalls === 2) {
        await new Promise<void>((resolve) => {
          releasePayment = resolve;
        });
      }
    }

    return false;
  });

  // 记录 payment 第 1 次预热响应已真正返回（playwright 的 fulfill 在 handler 返回后完成，这里用轮询兜底）
  page.on('response', (response) => {
    const url = response.url();
    if (url.includes('/integration-plugins') && url.includes('domain=payment') && response.status() === 200) {
      paymentFirstDone = true;
    }
  });

  await page.goto('/admin/integration-plugins/captcha', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.plugin-card')).toHaveCount(1, { timeout: 15000 });
  await expect(page.locator('.plugin-card').first()).toContainText('极验行为验证');
  await expect(page.locator('.plugins-state')).toHaveCount(0);

  // 等支付域预热完成，再切过去：第 2 次请求被挂起，此时应直接展示缓存，且不出现任何加载态
  await expect.poll(() => paymentCalls, { message: '支付域预热请求应已发出' }).toBeGreaterThanOrEqual(1);
  await expect.poll(() => paymentFirstDone, { message: '支付域预热响应应已返回' }).toBe(true);

  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '支付渠道' }).click();
  await expect(page).toHaveURL(/\/admin\/integration-plugins\/payment$/);
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝', { timeout: 10000 });
  await expect.poll(() => paymentCalls, { message: '切到支付域应触发刷新请求' }).toBe(2);
  // 刷新请求尚未返回：既不应有整块加载块，也不应有 .plugins-content 的刷新遮罩
  await expect(page.locator('.plugins-state')).toHaveCount(0);
  await expect(page.locator('.plugins-content .t-loading')).toHaveCount(0);
  // 放行支付域刷新
  releasePayment?.();

  // 切到慢接口的邮件域：等待期间仍保留支付域内容，不出现空白加载块；
  // 旧内容仍在 DOM 中但必须 inert（不可聚焦、不可操作），避免键盘触发上一域的写操作
  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '邮件发送' }).click();
  await page.waitForTimeout(300);
  await expect(page.locator('.plugins-state')).toHaveCount(0);
  await expect(page.locator('.plugin-card')).toHaveCount(1);
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝');
  await expect(page.locator('.plugins-content')).toHaveAttribute('inert');

  // 放行慢接口，数据到达后替换为邮件域
  mailReleases.forEach((release) => release());
  await expect(page.locator('.plugin-card').first()).toContainText('SMTP 邮件', { timeout: 10000 });
  await expect(page.locator('.plugins-state')).toHaveCount(0);
});

test('插件页：旧版 captcha?domain=mail 链接会被规范化到独立路径并打开邮件域', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端路由时序更稳定');

  await seedAdminSession(page);
  await mockAdminApi(page);

  await page.goto('/admin/integration-plugins/captcha?domain=mail', { waitUntil: 'domcontentloaded' });
  await expect(page).toHaveURL(/\/admin\/integration-plugins\/mail$/, { timeout: 10000 });
  await expect(page.locator('.plugin-card').first()).toContainText('SMTP 邮件', { timeout: 10000 });
  expect(new URL(page.url()).search).toBe('');
});

test('插件页：首屏请求未返回时切到已缓存域，再切冷域不会回到整块加载态', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端内容区与缓存时序更稳定');

  await seedAdminSession(page);

  const pending: Array<() => void> = [];
  await mockAdminApi(page, async (_route, domain) => {
    // captcha 首屏请求与 mail 冷域请求挂起；payment 立即返回，先完成预热
    if (domain === 'captcha' || domain === 'mail') {
      await new Promise<void>((resolve) => {
        pending.push(resolve);
      });
    }
    return false;
  });

  await page.goto('/admin/integration-plugins/captcha', { waitUntil: 'domcontentloaded' });
  // 首屏 captcha 挂起期间先切到已预热的 payment
  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '支付渠道' }).click();
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝', { timeout: 10000 });
  await expect(page.locator('.plugins-state')).toHaveCount(0);

  // 再切到冷域 mail（请求同样挂起）：应保留 payment 内容并覆盖式刷新，不得重新出现整块加载块
  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '邮件发送' }).click();
  await page.waitForTimeout(300);
  await expect(page.locator('.plugins-state')).toHaveCount(0);
  await expect(page.locator('.plugin-card').first()).toContainText('支付宝');
  await expect(page.locator('.plugins-content')).toHaveAttribute('inert');

  // 放行全部挂起请求：mail 内容替换，inert 解除
  pending.forEach((release) => release());
  await expect(page.locator('.plugin-card').first()).toContainText('SMTP 邮件', { timeout: 10000 });
  await expect(page.locator('.plugins-content')).not.toHaveAttribute('inert');
});

test('插件页：冷域首次加载失败显示错误与重试，不把上一域卡片当成当前域', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '桌面端内容区与缓存时序更稳定');

  await seedAdminSession(page);

  let mailCalls = 0;
  await mockAdminApi(page, async (route, domain) => {
    if (domain !== 'mail') return false;
    mailCalls += 1;
    // 预热与首次切域都失败，只有点「重新加载」后的请求成功
    if (mailCalls <= 2) {
      await route.fulfill({
        contentType: 'application/json',
        body: JSON.stringify({ code: 50000, message: '邮件插件列表加载失败' }),
      });
      return true;
    }
    return false;
  });

  await page.goto('/admin/integration-plugins/captcha', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('.plugin-card').first()).toContainText('极验行为验证', { timeout: 15000 });

  await page.locator('.plugins-tabs .t-tabs__nav-item', { hasText: '邮件发送' }).click();
  await expect(page).toHaveURL(/\/admin\/integration-plugins\/mail$/);

  // 错误态出现，且不展示上一域（人机验证）的卡片
  await expect(page.locator('.data-state__error')).toBeVisible({ timeout: 10000 });
  await expect(page.locator('.data-state__error')).toContainText('邮件插件列表加载失败');
  await expect(page.locator('.plugin-card')).toHaveCount(0);

  // 点击重试后重新请求并成功
  await page.locator('.data-state__retry').click();
  await expect(page.locator('.plugin-card').first()).toContainText('SMTP 邮件', { timeout: 10000 });
  await expect(page.locator('.data-state__error')).toHaveCount(0);
  expect(mailCalls).toBe(3);
});
