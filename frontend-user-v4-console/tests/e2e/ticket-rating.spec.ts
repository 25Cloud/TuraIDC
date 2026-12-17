import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 工单满意度评价流程回归。
 *
 * 后端三个环节必须同时成立，前端才有东西可渲染：
 *  1. 工单详情载荷带 rating_invited_at（决定是否展示评分入口）；
 *  2. 带 satisfaction_rating（决定展示「已评价」还是评分表单）；
 *  3. POST /tickets/{id}/rating 落库后重载详情。
 *
 * 历史上第 1、2 点都缺过：TicketDetailResource 白名单没有这两个字段，
 * 于是已关闭工单的评分表单永远不出现，整个满意度统计为空。
 * 这里用**真实形状**的响应锁住契约，不用自行补齐字段的假数据。
 */

const CLOSED_TICKET_INVITED: Record<string, unknown> = {
  id: 501,
  user_id: 1,
  department: 'support',
  department_label: '技术支持',
  subject: '服务器无法启动',
  priority: 2,
  priority_label: '中',
  status: 3,
  status_label: '已关闭',
  service_id: null,
  assignee_id: null,
  close_reason: 'resolved',
  close_reason_label: '已解决',
  created_at: '2026-12-10 09:00:00',
  updated_at: '2026-12-12 10:00:00',
  // 已关闭 + 已邀请 + 未评价 → 应展示评分表单
  satisfaction_rating: null,
  satisfaction_comment: null,
  rating_invited_at: '2026-12-12 10:00:00',
  rated_at: null,
  user: { id: 1, email: 'e2e@example.com', nickname: 'e2e用户', display_name: 'e2e用户' },
  service: null,
  assignee: null,
  replies_summary: { total: 0, default_page_size: 20 },
};

const CLOSED_TICKET_RATED: Record<string, unknown> = {
  ...CLOSED_TICKET_INVITED,
  satisfaction_rating: 5,
  satisfaction_comment: '响应很快',
  rated_at: '2026-12-12 11:00:00',
};

async function seedClientSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'ticket-rating-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });
}

/**
 * 装配工单详情页的接口桩。
 *
 *  是详情返回的工单对象， 捕获 POST /tickets/{id}/rating 的请求体。
 */
async function mockClientApi(
  page: Page,
  options: { ticket: Record<string, unknown>; onRate?: (body: unknown) => void },
) {
  let rated = false;

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const pathname = url.pathname;
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    // 评价提交：记录请求体，之后详情返回已评价状态
    if (method === 'POST' && /\/tickets\/\d+\/rating$/.test(pathname)) {
      const body = route.request().postDataJSON();
      options.onRate?.(body);
      rated = true;

      return respond({ rating: 5, rated_at: '2026-12-12 11:00:00' });
    }

    // 工单详情：评价前返回未评价，评价后返回已评价
    if (/\/tickets\/\d+$/.test(pathname)) {
      return respond({ ticket: rated ? CLOSED_TICKET_RATED : options.ticket });
    }

    // 待评价数量（列表红点用）
    if (pathname.endsWith('/tickets/pending-ratings')) {
      return respond({ pending: rated ? 0 : 1 });
    }

    return respond({ list: [], total: 0 });
  });
}

test.describe('工单满意度评价', () => {
  test('已关闭且已邀请的工单展示评分入口', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page, { ticket: CLOSED_TICKET_INVITED });

    await page.goto('/client/tickets/501');

    // 邀请文案 + 评分组件都要出现：缺 rating_invited_at 时两者都不渲染
    await expect(page.getByText('工单已关闭，请为本次服务打分')).toBeVisible();
    await expect(page.getByRole('button', { name: '提交评价' })).toBeVisible();
  });

  test('未邀请的已关闭工单不展示评分入口', async ({ page }) => {
    await seedClientSession(page);
    await mockClientApi(page, {
      ticket: { ...CLOSED_TICKET_INVITED, rating_invited_at: null },
    });

    await page.goto('/client/tickets/501');

    await expect(page.getByText('工单已关闭，请为本次服务打分')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '提交评价' })).toHaveCount(0);
  });

  test('提交评价会发出 POST 并展示已评价结果', async ({ page }) => {
    const rated: unknown[] = [];
    await seedClientSession(page);
    await mockClientApi(page, {
      ticket: CLOSED_TICKET_INVITED,
      onRate: (body) => rated.push(body),
    });

    await page.goto('/client/tickets/501');

    // 选 5 星再提交
    const stars = page.locator('.t-rate__item');
    if (await stars.count()) {
      await stars.nth(4).click();
    }

    await page.getByRole('button', { name: '提交评价' }).click();

    // 请求真的发出去了，且带了评分
    await expect.poll(() => rated.length).toBe(1);
    expect((rated[0] as { rating?: number }).rating).toBe(5);

    // 重载后展示已评价结果，评分表单消失
    await expect(page.getByText(/您已评价/)).toBeVisible();
    await expect(page.getByRole('button', { name: '提交评价' })).toHaveCount(0);
  });

  test('未选评分时提交会被拦下', async ({ page }) => {
    const rated: unknown[] = [];
    await seedClientSession(page);
    await mockClientApi(page, {
      ticket: CLOSED_TICKET_INVITED,
      onRate: (body) => rated.push(body),
    });

    await page.goto('/client/tickets/501');

    // 不选星直接提交：前端应提示而不是发请求
    await page.getByRole('button', { name: '提交评价' }).click();

    await expect(page.getByText('请先选择评分')).toBeVisible();
    expect(rated.length).toBe(0);
  });
});
