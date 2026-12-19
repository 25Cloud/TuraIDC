import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 控制台工单富文本正文的列表符号回归。
 *
 * 与官网/管理端同一个根因：style/reset.less 把 `ul/dl/li` 的 list-style 统一清成
 * none（布局列表要用），而 `.message-rich` 里渲染的是解码后的富文本正文，
 * 客户贴过来的「1. 2.」「- 」在气泡里只剩缩进。
 */

const USER_INFO = {
  id: 1,
  name: 'e2e用户',
  nickname: 'e2e用户',
  email: 'e2e@example.com',
  phone: '13800000000',
  cash_balance: '0.00',
  is_verified: 0,
  created_at: '2026-08-20 10:00:00',
};

const TICKET_ID = 9;

const TICKET = {
  id: TICKET_ID,
  subject: '网络丢包',
  status: 'open',
  priority: 'normal',
  department: 'support',
  content: ['<ul>', '<li>出问题的是 9929 线路</li>', '<li>从 21:05 开始丢包</li>', '</ul>'].join('\n'),
  created_at: '2026-12-19 21:10:00',
  updated_at: '2026-12-19 21:12:00',
  replies: [] as Record<string, unknown>[],
};

async function mockClientApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'ticket-rich-list-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return respond(USER_INFO);
    if (url.pathname.endsWith(`/tickets/${TICKET_ID}/replies`)) {
      return respond({ list: [], total: 0, page: 1, page_size: 100 });
    }
    if (url.pathname.endsWith(`/tickets/${TICKET_ID}`)) return respond({ ticket: TICKET });
    if (url.pathname.endsWith('/notifications/unread-count')) return respond({ count: 0 });
    if (url.pathname.endsWith('/notifications/feed')) return respond({ list: [], unread_count: 0 });

    return respond({ list: [], total: 0 });
  });

  await page.route('**/api/v2/site/**', (route: Route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
  );
}

test('控制台工单富文本正文的清单保留圆点与缩进', async ({ page }) => {
  await mockClientApi(page);
  await page.goto(`/client/tickets/${TICKET_ID}`, { waitUntil: 'domcontentloaded' });

  const rich = page.locator('.message-rich').first();
  await expect(rich).toBeVisible();
  await expect(rich).toContainText('9929 线路');

  const list = rich.locator('ul');
  await expect(list.locator('li')).toHaveCount(2);

  expect(await list.evaluate((el) => getComputedStyle(el).listStyleType)).toBe('disc');
  expect(
    await list
      .locator('li')
      .first()
      .evaluate((el) => getComputedStyle(el).listStyleType),
  ).toBe('disc');

  const indent = await list.evaluate((el) => Number.parseFloat(getComputedStyle(el).paddingLeft) || 0);
  expect(indent).toBeGreaterThan(10);
});
