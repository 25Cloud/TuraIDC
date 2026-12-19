import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 控制台侧公告正文的列表符号回归。
 *
 * 公告/帮助/站内信公告弹窗都用 shared 的 renderMarkdown 产出 <ol>/<li>，
 * 但 style/reset.less 把 `ul, dl, li, dd, dt` 的 list-style 统一清成 none，
 * 而 .reader-content / .inbox-detail__content 过去没有补回符号，
 * 结果站长写的「1. 维护时间」在控制台只剩缩进（官网同样问题的控制台副本）。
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

/** 与生产公告同形的正文：编号项 + 短横线项 */
const NOTICE_CONTENT = [
  '尊敬的客户：',
  '接机房通知，泉州节点将进行机房断电维护，详情如下：',
  '',
  '1. 维护时间',
  '12 月 02 日 00:00 开始',
  '',
  '2. 预计时长',
  '8–12 小时',
  '',
  '补充说明：',
  '',
  '- 请提前备份数据',
  '- 维护期间节点无法开机',
].join('\n');

const NOTICE_DETAIL = {
  id: 7,
  title: '泉州节点机房断电维护通知',
  content: NOTICE_CONTENT,
  summary: '维护摘要',
  category_id: 1,
  category_name: '维护通知',
  publish_at: '2026-12-19 18:26:23',
  view_count: 58,
};

async function mockClientApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'content-markers-test-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const method = route.request().method();
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) return respond(USER_INFO);
    if (url.pathname.endsWith('/content/overview')) return respond({});
    if (url.pathname.endsWith('/notifications/unread-count')) return respond({ count: 1 });
    if (url.pathname.endsWith('/notifications/feed')) {
      return respond({
        list: [
          {
            id: 'notice-7',
            raw_id: 7,
            source: 'notice',
            type: 'notice',
            type_label: '系统公告',
            title: NOTICE_DETAIL.title,
            summary: NOTICE_DETAIL.summary,
            link: '/client/notices/7',
            read: false,
            created_at: '2026-12-19 18:26:23',
          },
        ],
        unread_count: 1,
      });
    }
    if (url.pathname.endsWith('/notices/7/read-state')) return respond({});
    if (url.pathname.endsWith('/notices/7') && method === 'GET') return respond(NOTICE_DETAIL);

    return respond({ list: [], total: 0 });
  });

  // 站点品牌配置不在 client 前缀下，单独拦截避免测试请求真实接口
  await page.route('**/api/v2/site/**', (route: Route) =>
    route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data: {} }) }),
  );
}

test.describe('公告正文的列表符号', () => {
  test('公告详情页保留 1. 2. 序号与缩进', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/notices/7', { waitUntil: 'domcontentloaded' });

    const container = page.locator('.reader-content');
    await expect(container).toContainText('维护时间');

    const orderedList = container.locator('ol');
    await expect(orderedList).toHaveCount(1);
    await expect(orderedList.locator('li')).toHaveCount(2);

    expect(await orderedList.evaluate((el) => getComputedStyle(el).listStyleType)).toBe('decimal');
    expect(
      await orderedList
        .locator('li')
        .first()
        .evaluate((el) => getComputedStyle(el).listStyleType),
    ).toBe('decimal');

    const bulletList = container.locator('ul');
    await expect(bulletList.locator('li')).toHaveCount(2);
    expect(await bulletList.evaluate((el) => getComputedStyle(el).listStyleType)).toBe('disc');

    const indent = await orderedList.evaluate((el) => Number.parseFloat(getComputedStyle(el).paddingLeft) || 0);
    expect(indent).toBeGreaterThan(10);
  });

  test('消息中心公告弹窗同样保留序号', async ({ page }) => {
    await mockClientApi(page);
    await page.goto('/client/dashboard', { waitUntil: 'domcontentloaded' });

    await page.locator('button[title="消息中心"]').click();
    await page.locator('.inbox-item', { hasText: NOTICE_DETAIL.title }).click();

    const dialog = page.locator('.t-dialog');
    await expect(dialog).toBeVisible();

    const content = dialog.locator('.inbox-detail__content');
    await expect(content).toContainText('维护时间');

    const orderedList = content.locator('ol');
    await expect(orderedList.locator('li')).toHaveCount(2);
    expect(await orderedList.evaluate((el) => getComputedStyle(el).listStyleType)).toBe('decimal');
    expect(
      await orderedList
        .locator('li')
        .first()
        .evaluate((el) => getComputedStyle(el).listStyleType),
    ).toBe('decimal');
  });
});
