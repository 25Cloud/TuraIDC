import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 客户运营页的权限分区与防误操作回归。
 *
 * 本页三个 tab 的权限要求不同：
 *  - 工单满意度：ticket.list（与工单列表同权限）
 *  - 客户关怀 / 站内信群发：settings.manage（会触达全部客户）
 *
 * 页面入口按 ticket.list 放行，所以必须按权限裁剪 tab 与请求：
 * 只有 ticket.list 的角色看到「关怀」「群发」后点了会被后端 403，
 * 只有 settings.manage 的角色又进不来页面——两个方向都要锁住。
 *
 * 另外锁两件防误操作的事：
 *  - 配置读取失败时禁止保存（否则默认值会覆盖线上配置）
 *  - 群发预览的过期响应必须丢弃（否则显示的收件人数与实际发送不符）
 */

const ADMIN_INFO_FULL = {
  admin: { id: 1, username: 'ops-full', nickname: '运营管理员', permissions: ['*'] },
  features: { auto_refund: false },
};

const ADMIN_INFO_TICKET_ONLY = {
  admin: { id: 2, username: 'ops-ticket', nickname: '客服', permissions: ['ticket.list'] },
  features: { auto_refund: false },
};

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'ops-e2e-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

const SATISFACTION = {
  total: 10,
  average: 4.5,
  positive_rate: 90,
  distribution: [
    { rating: 5, count: 8 },
    { rating: 3, count: 2 },
  ],
};

const CARE_CONFIG = {
  enabled: true,
  scene_expiring_enabled: true,
  expiring_days: 7,
  scene_low_balance_enabled: true,
  low_balance_threshold: '50.00',
  scene_inactive_enabled: false,
  inactive_days: 30,
  churn_days: 180,
  dedupe_days: 7,
};

/**
 * 模拟管理端接口。
 *
 * `failCareConfig` 让关怀配置接口返回 500，用于验证「读取失败禁止保存」；
 * `previewDelays` 给预览接口设置延迟（毫秒），用于制造过期响应。
 */
async function mockAdminApi(
  page: Page,
  adminInfo: Record<string, unknown>,
  options: { failCareConfig?: boolean; previewDelays?: number[] } = {},
) {
  let previewCall = 0;

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const pathname = new URL(route.request().url()).pathname;
    const ok = (data: unknown) =>
      route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) return ok(adminInfo);

    if (pathname.endsWith('/tickets/satisfaction/summary')) return ok(SATISFACTION);
    if (pathname.endsWith('/tickets/satisfaction/negative')) return ok({ list: [], total: 0 });

    if (pathname.endsWith('/customer-care/config')) {
      if (options.failCareConfig) {
        return route.fulfill({
          status: 500,
          contentType: 'application/json',
          body: JSON.stringify({ code: 50000, message: '服务暂时不可用' }),
        });
      }

      return ok(CARE_CONFIG);
    }

    if (pathname.endsWith('/broadcasts')) return ok({ list: [], total: 0 });

    if (pathname.endsWith('/broadcasts/preview')) {
      // 按调用次序返回不同的延迟与人数，用于制造「先发后到」的竞态
      const delays = options.previewDelays ?? [];
      const delay = delays[previewCall] ?? 0;
      const count = previewCall === 0 ? 1 : 100;
      previewCall++;

      if (delay > 0) {
        await new Promise((resolve) => setTimeout(resolve, delay));
      }

      return ok({ count });
    }

    return ok({ list: [], total: 0 });
  });
}

test.describe('客户运营', () => {
  test('有 settings.manage 的角色能看到三个 tab', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page, ADMIN_INFO_FULL);

    await page.goto('/admin/operations');

    await expect(page.getByText('工单满意度')).toBeVisible();
    await expect(page.getByText('客户关怀')).toBeVisible();
    await expect(page.getByText('站内信群发')).toBeVisible();
  });

  test('只有 ticket.list 的角色看不到关怀与群发 tab', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page, ADMIN_INFO_TICKET_ONLY);

    await page.goto('/admin/operations');

    // 满意度仍可见（该 tab 只要求 ticket.list）
    await expect(page.getByText('工单满意度')).toBeVisible();

    // 关怀与群发按权限裁掉，避免出现点了会被 403 的入口
    await expect(page.getByText('客户关怀')).toHaveCount(0);
    await expect(page.getByText('站内信群发')).toHaveCount(0);
  });

  test('配置读取失败时保存按钮不可用', async ({ page }) => {
    await seedAdminSession(page);
    await mockAdminApi(page, ADMIN_INFO_FULL, { failCareConfig: true });

    await page.goto('/admin/operations');
    await page.getByText('客户关怀').click();

    // 读取失败后 careLoaded=false，保存按钮必须禁用——
    // 否则会拿表单默认值覆盖线上真实配置（包括把功能关掉）
    const saveButton = page.getByRole('button', { name: '保存' });
    await expect(saveButton).toBeDisabled();
  });

  test('群发预览的过期响应会被丢弃', async ({ page }) => {
    await seedAdminSession(page);
    // 第一次预览延迟 800ms 返回 1 人，第二次立即返回 100 人。
    // 若不丢弃过期响应，界面会停在 1 人，而实际发送用的是第二次的筛选。
    await mockAdminApi(page, ADMIN_INFO_FULL, { previewDelays: [800, 0] });

    await page.goto('/admin/operations');
    await page.getByText('站内信群发').click();

    const newBroadcast = page.getByRole('button', { name: '新建群发' });
    if (await newBroadcast.count()) {
      await newBroadcast.click();
    }

    // 连续切换筛选触发两次预览
    const statusSelect = page.getByPlaceholder('账号状态');
    if (await statusSelect.count()) {
      await statusSelect.click();
      await page.getByText('正常').first().click();
      await page.getByText('已禁用').first().click();
    }

    // 等待足够长时间让两个响应都返回，最终应显示后一次的结果
    await page.waitForTimeout(1500);
    await expect(page.getByText('100')).toBeVisible();
  });
});
