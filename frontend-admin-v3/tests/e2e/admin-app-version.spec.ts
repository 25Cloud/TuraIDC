import { readFileSync } from 'node:fs';
import path from 'node:path';

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 侧栏版本号回归。
 *
 * 之前版本号读的是 frontend-admin-v3/package.json，发布时没人改，长期停在 v0.5.0，
 * 而系统已经到 v0.5.3。现在真源改成 docs/internal/changelog.md 的最新版本小节
 * （发布提交必然要改的那一处），构建期注入 __APP_VERSION__。
 *
 * 同时盯住间距：名称和版本是同一个链接里的两个 span，光靠 flex gap 会粘成
 * 「TuraIDCv0.5.3」，文字之间必须本身带分隔。
 */

/** 从变更记录里取当前版本号——与构建期注入读的是同一处 */
function changelogVersion(): string {
  const repositoryRoot = path.resolve(process.cwd(), '..');
  const changelog = readFileSync(path.join(repositoryRoot, 'docs/internal/changelog.md'), 'utf8');
  const matched = /^##\s*\[v?(\d+\.\d+\.\d+)\]/m.exec(changelog);

  return matched ? matched[1] : '';
}

async function openDashboard(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'app-version-test-token');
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
      return respond({ admin: { id: 1, username: 'app-version', nickname: 'app-version', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/dashboard') || url.pathname.includes('/dashboard/')) {
      return respond({});
    }

    return respond({ list: [], total: 0 });
  });

  await page.goto('/admin', { waitUntil: 'domcontentloaded' });
}

test('侧栏版本号跟随变更记录，且系统名与版本号之间有间隔', async ({ page }, testInfo) => {
  test.skip(testInfo.project.name !== 'desktop', '侧栏版本链接只在桌面布局直接可见，窄屏走抽屉');

  const expected = changelogVersion();
  expect(expected, 'docs/internal/changelog.md 里应有形如 ## [v0.5.3] 的版本小节').not.toBe('');

  await openDashboard(page);

  const versionLink = page.locator('.tdesign-starter-side-nav-version');
  await expect(versionLink).toBeVisible();

  // 版本号必须是最新发布节的版本，不能再是 package.json 里的历史值
  await expect(versionLink).toContainText(`v${expected}`);

  // 名称与版本之间至少有空白：\s 覆盖普通空格与不换行空格
  const text = (await versionLink.textContent())?.replace(/\u00A0/g, ' ') ?? '';
  expect(text.trim()).toMatch(/^TuraIDC\s+v\d+\.\d+\.\d+$/);
});
