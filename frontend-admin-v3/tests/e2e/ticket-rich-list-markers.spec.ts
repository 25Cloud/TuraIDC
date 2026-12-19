import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 工单富文本正文的列表符号回归。
 *
 * 历史工单里有被整段 HTML 转义过的正文，解码净化后走 `.message-content--rich`
 * 渲染。管理端 style/reset.less 把 `ul/dl/li` 的 list-style 统一清成 none
 * （布局列表要用），富文本正文跟着丢符号：客户贴过来的「1. 2.」「- 」只剩缩进。
 *
 * 这里用未转义的 HTML 正文（resolveRichTextContent 同样按富文本处理）断言
 * ul/li 的 list-style-type 回到 disc，且列表真的有缩进。
 */

const TICKET_ID = 9;

const RICH_CONTENT = ['<ul>', '<li>出问题的是 9929 线路</li>', '<li>从 21:05 开始丢包</li>', '</ul>'].join('\n');

const TICKET = {
  id: TICKET_ID,
  user_id: 1,
  subject: '网络丢包',
  status: 'open',
  department: 'support',
  priority: 'normal',
  content: RICH_CONTENT,
  created_at: '2026-12-19 21:10:00',
  updated_at: '2026-12-19 21:12:00',
  user: { id: 1, display_name: '测试客户' },
  replies: [] as Record<string, unknown>[],
};

async function mockAdminApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'ticket-rich-list-token');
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
      return respond({ admin: { id: 1, username: 'ticket-rich', nickname: 'ticket-rich', permissions: ['*'] } });
    }
    // 详情接口的 data 是 { ticket }，回复单独走 /replies
    if (new RegExp(`/tickets/${TICKET_ID}$`).test(url.pathname)) {
      return respond({ ticket: TICKET });
    }
    if (url.pathname.endsWith(`/tickets/${TICKET_ID}/replies`)) {
      return respond({ list: [], total: 0, page: 1, page_size: 100 });
    }

    return respond({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

test('工单富文本正文的清单保留圆点与缩进', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name === 'mobile', '工单详情在窄屏是抽屉/折叠形态，这里锁桌面与平板的气泡排版');

  await mockAdminApi(page);
  await page.goto(`/admin/ticket-conversations/${TICKET_ID}`, { waitUntil: 'domcontentloaded' });

  const rich = page.locator('.message-content--rich').first();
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
