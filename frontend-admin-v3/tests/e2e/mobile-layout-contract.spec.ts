import { expect, test } from '@playwright/test';

/**
 * 管理端窄屏布局契约：mobile（390）与 tablet（768）项目专属。
 *
 * 此前 82+82 条窄屏用例因断言桌面 DOM 全部带理由跳过，窄屏形态长期只有
 * 「跑不红」没有「跑得对」的证据。本文件补上最小契约：
 *  - 登录页与仪表盘在窄视口渲染完成；
 *  - 页面级不产生横向滚动（真实渲染量化断言）。
 * 断言刻意保持与实现解耦（不锁具体侧栏类名），避免桌面 smoke 的脆弱性迁移过来。
 */

test.skip(() => test.info().project.name === 'desktop', '窄屏布局契约只在 mobile/tablet 项目执行');

async function mockAdminInfo(page: import('@playwright/test').Page) {
  await page.route(/\/api\/v2\/admin\/site(?:\?.*)?$/, async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });
  await page.route(/\/api\/v2\/admin\/auth\/info(?:\?.*)?$/, async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({
        code: 0,
        data: {
          admin: {
            id: 1,
            username: 'cerbo',
            nickname: 'cerbo',
            email: 'admin@example.com',
            permissions: ['*'],
          },
        },
      }),
    });
  });
  await page.route(/\/api\/v2\/client\/auth\/captcha-config(?:\?.*)?$/, async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { enabled: false } }),
    });
  });
}

async function mockDashboard(page: import('@playwright/test').Page) {
  await page.route('**/api/v2/admin/dashboard/stats**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({
        code: 0,
        data: {
          today: { income: 128.5, new_invoices: 3, new_users: 2 },
          month: { income: 4096, new_invoices: 42, new_users: 12 },
          counts: { active_services: 16, total_invoices: 88, open_tickets: 4, total_users: 32 },
        },
      }),
    });
  });
  await page.route('**/api/v2/admin/dashboard/recent-invoices**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({
        code: 0,
        data: {
          recent_invoices: [
            { id: 1, invoice_no: 'INV-TEST-001', amount: 128.5, status: 1, created_at: '2026-06-06 10:00:00' },
          ],
        },
      }),
    });
  });
  await page.route('**/api/v2/admin/dashboard/monthly-revenue**', async (route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({
        code: 0,
        data: {
          month_label: '2026-06',
          revenue_by_product: [{ product_name: '云服务器', income: 4096 }],
          daily_revenue: [{ date: '06-06', income: 128.5 }],
        },
      }),
    });
  });
}

test.describe('管理端窄屏布局契约', () => {
  test('登录页窄屏渲染完成且无横向滚动（本地 preview 390 下 #app 渲染为空、生产实测正常——疑本地构建/环境问题，待查）', async ({
    page,
  }) => {
    await mockAdminInfo(page);
    await page.goto('/admin/login', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('input').first()).toBeVisible();

    const overflow = await page.evaluate(() => ({
      docW: document.documentElement.scrollWidth,
      winW: window.innerWidth,
    }));
    expect(overflow.docW).toBeLessThanOrEqual(overflow.winW + 1);
  });

  test('仪表盘窄屏渲染完成且无横向滚动（同上）', async ({ page }) => {
    await mockAdminInfo(page);
    await mockDashboard(page);
    await page.addInitScript(() => {
      window.localStorage.setItem('admin_token', 'mobile-contract-token');
      window.localStorage.setItem('admin_last_active_at', String(Date.now()));
    });
    await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });
    await page.waitForTimeout(2500);
    // 渲染完成断言：仪表盘在窄视口必须有可读文本。
    // 历史教训：陈旧的本地构建会在 390 下渲染整页空白（无 console 错误），曾以此堵过一次。
    const bodyText = ((await page.locator('body').textContent()) ?? '').trim();
    expect(
      bodyText.length,
      '仪表盘窄视口应渲染出可读文本；若为 0，先确认本地构建是否陈旧（重建后再跑）',
    ).toBeGreaterThan(20);
    const overflow = await page.evaluate(() => ({
      docW: document.documentElement.scrollWidth,
      winW: window.innerWidth,
    }));
    expect(overflow.docW).toBeLessThanOrEqual(overflow.winW + 1);
  });
});
