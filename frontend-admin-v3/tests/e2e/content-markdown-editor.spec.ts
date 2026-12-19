import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 公告/帮助正文编辑器（Markdown 工具栏 + 预览）。
 *
 * 背景：正文一直是纯文本域，站长只能盲写；而正文的渲染口径是 markdown
 * （官网与控制台都用 shared 的 createMarkdownRenderer），写 markdown 看不到效果，
 * 写普通文本又不知道「1.」会被渲染成编号列表。
 *
 * 这里覆盖三件事：工具栏真的改写了正文、预览能出编号列表（符号不能被 reset 清掉）、
 * 预览用的是与线上同一份渲染器。
 */

/** 与生产公告同形的正文 */
const ARTICLE_CONTENT = [
  '尊敬的客户：',
  '接机房通知，泉州节点将进行机房断电维护，详情如下：',
  '',
  '1. 维护时间',
  '12 月 02 日 00:00 开始',
  '',
  '2. 预计时长',
  '8–12 小时',
].join('\n');

const ARTICLE = {
  id: 5,
  content_type: 'notice',
  title: '泉州节点机房断电维护通知',
  category_id: 1,
  slug: '',
  summary: '维护摘要',
  content: ARTICLE_CONTENT,
  keywords: '',
  status: 1,
  is_pinned: 0,
  is_recommended: 0,
  cover_image: '',
  sort_order: 0,
  publish_at: '2026-12-19 18:26:23',
  operator: '',
  remark: '',
};

async function mockAdminApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'markdown-editor-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/site/config**', async (route: Route) => {
    await route.fulfill({
      contentType: 'application/json',
      body: JSON.stringify({ code: 0, data: { site_name: '测试站点' } }),
    });
  });

  await page.route('**/api/v2/admin/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'md-editor', nickname: 'md-editor', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/content/categories')) {
      return respond({ list: [{ id: 1, name: '维护通知', content_type: 'notice', articles_count: 1 }], total: 1 });
    }
    if (url.pathname.endsWith('/content/articles/5')) {
      return respond(ARTICLE);
    }

    return respond({});
  });
}

async function openEditor(page: Page) {
  await mockAdminApi(page);
  await page.goto('/admin/content/notices/5', { waitUntil: 'domcontentloaded' });

  const editor = page.locator('.md-editor');
  await expect(editor).toBeVisible();
  const textarea = editor.locator('textarea');
  await expect(textarea).toHaveValue(/维护时间/);
  return { editor, textarea };
}

/** 在正文里按文本定位并选中一段（工具栏按 DOM 选区工作，必须先真的选中） */
async function selectText(page: Page, text: string) {
  await page.evaluate((needle) => {
    const element = document.querySelector('.md-editor textarea') as HTMLTextAreaElement | null;
    if (!element) throw new Error('textarea not found');
    const start = element.value.indexOf(needle);
    if (start < 0) throw new Error(`text not found: ${needle}`);
    element.focus();
    element.setSelectionRange(start, start + needle.length);
  }, text);
}

test.describe('公告正文 Markdown 编辑器', () => {
  test('工具栏「加粗」把选中文字包成 **…**，并给出 Markdown 解析提示', async ({ page }) => {
    const { editor, textarea } = await openEditor(page);

    await expect(editor).toContainText('正文按 Markdown 解析');

    await selectText(page, '泉州节点');
    await editor.getByRole('button', { name: '加粗' }).click();

    await expect(textarea).toHaveValue(/\*\*泉州节点\*\*/);
  });

  test('工具栏「无序列表」给当前行加短横线前缀', async ({ page }) => {
    const { editor, textarea } = await openEditor(page);

    await selectText(page, '接机房通知');
    await editor.getByRole('button', { name: '无序列表' }).click();

    await expect(textarea).toHaveValue(/\n- 接机房通知/);
  });

  test('预览用线上同一份渲染器，编号列表带序号而不是只剩缩进', async ({ page }) => {
    const { editor } = await openEditor(page);

    await editor.locator('.t-switch').click();

    const preview = editor.locator('.md-prose');
    await expect(preview).toBeVisible();
    await expect(preview).toContainText('维护时间');

    const orderedList = preview.locator('ol');
    await expect(orderedList).toHaveCount(1);
    await expect(orderedList.locator('li')).toHaveCount(2);

    // 管理端 reset 把 li 的 list-style 清成 none，预览必须补回来，否则「预览好看、线上也好看」不成立
    expect(await orderedList.evaluate((el) => getComputedStyle(el).listStyleType)).toBe('decimal');
    expect(
      await orderedList
        .locator('li')
        .first()
        .evaluate((el) => getComputedStyle(el).listStyleType),
    ).toBe('decimal');
  });
});
