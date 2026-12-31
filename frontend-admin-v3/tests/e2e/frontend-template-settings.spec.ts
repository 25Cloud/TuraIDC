import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 站点设置 → 界面模板（后台全局配置）。
 *
 * 钉住四件事：
 *  1) 模板选项来自后端注册表接口，不是前端写死的；
 *  2) 保存时把用户控制台模板作为 basic 分组设置提交；
 *  3) 管理端不出现在可选模板列表（固定 TDesign，不参与切换）；
 *  4) 官网目前只有 Element Plus 一个选项，预留机制可扩展。
 */

async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'frontend-template-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

async function mockAdminApi(page: Page, savedPayloads: Array<Record<string, unknown>>) {
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname;
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) {
      return reply({
        admin: { id: 1, username: 'template-tester', nickname: 'template-tester', permissions: ['*'] },
      });
    }

    if (pathname.endsWith('/frontend-templates')) {
      return reply({
        surfaces: {
          www: {
            key: 'frontend_template_www',
            label: '官网',
            description: '',
            default: 'element',
            active: 'element',
            templates: [{ id: 'element', label: 'Element Plus', description: '', ui: 'element-plus' }],
          },
          console: {
            key: 'frontend_template_console',
            label: '用户控制台',
            description: '',
            default: 'tdesign',
            active: 'tdesign',
            templates: [
              { id: 'tdesign', label: 'TDesign', description: '', ui: 'tdesign-vue-next' },
              { id: 'arco', label: 'Arco Design', description: '', ui: '@arco-design/web-vue' },
            ],
          },
        },
      });
    }

    if (pathname.endsWith('/settings') && route.request().method() === 'POST') {
      savedPayloads.push(route.request().postDataJSON() as Record<string, unknown>);
      return reply({ id: 'settings', status: 'completed', message: '配置已更新' });
    }

    if (pathname.endsWith('/settings')) {
      const list = [
        { key: 'site_name', value: '模板测试站' },
        { key: 'frontend_template_www', value: 'element' },
        { key: 'frontend_template_console', value: 'tdesign' },
      ];
      return reply({ list, total: list.length, page: 1, page_size: 100 });
    }

    return reply({ list: [], total: 0, page: 1, page_size: 20 });
  });
}

test('后台站点设置可从注册表选择控制台模板并保存', async ({ page }) => {
  const savedPayloads: Array<Record<string, unknown>> = [];
  await seedAdminSession(page);
  await mockAdminApi(page, savedPayloads);

  await page.goto('/admin/site-info', { waitUntil: 'domcontentloaded' });

  const sectionHeading = page.getByRole('heading', { name: '界面模板' });
  await expect(sectionHeading).toBeVisible();

  const wwwField = page
    .locator('.admin-field')
    .filter({ has: page.locator('.admin-field__label', { hasText: '官网模板' }) });
  const consoleField = page
    .locator('.admin-field')
    .filter({ has: page.locator('.admin-field__label', { hasText: '用户控制台模板' }) });
  await expect(wwwField.locator('.t-select')).toBeVisible();
  await expect(consoleField.locator('.t-select')).toBeVisible();

  // 管理端不参与模板切换：页面不应出现管理端模板选项。
  await expect(page.locator('.admin-field__label', { hasText: '管理端模板' })).toHaveCount(0);

  // 官网模板下拉只有 Element Plus（预留机制，第二套可后续接入）。
  await wwwField.locator('.t-select').click();
  const popup = page.locator('.t-popup:visible');
  await expect(popup.locator('.t-select-option')).toHaveCount(1);
  await expect(popup.locator('.t-select-option')).toHaveText(/Element Plus/);
  await page.keyboard.press('Escape');

  // 控制台下拉从后端注册表加载 TDesign / Arco Design，选择 Arco Design。
  await consoleField.locator('.t-select').click();
  const options = page.locator('.t-popup:visible .t-select-option');
  await expect(options).toHaveCount(2);
  await expect(options.nth(0)).toContainText('TDesign');
  await expect(options.nth(1)).toContainText('Arco Design');
  await options.filter({ hasText: 'Arco Design' }).click();

  const saveRequest = page.waitForRequest(
    (request) => request.url().endsWith('/api/v2/admin/settings') && request.method() === 'POST',
  );
  await page.getByRole('button', { name: '保存设置' }).click();
  const payload = (await saveRequest).postDataJSON() as {
    group: string;
    settings: Record<string, unknown>;
  };

  expect(payload.group).toBe('basic');
  expect(payload.settings.frontend_template_console).toBe('arco');
  expect(payload.settings.frontend_template_www).toBe('element');
  expect(savedPayloads.length).toBeGreaterThan(0);
  await expect
    .poll(() =>
      savedPayloads.some((item) => (item.settings as Record<string, unknown>)?.frontend_template_console === 'arco'),
    )
    .toBe(true);
});
