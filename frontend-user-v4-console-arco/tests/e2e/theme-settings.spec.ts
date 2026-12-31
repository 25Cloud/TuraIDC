import { generate, getRgbStr } from '@arco-design/color';
import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import { mockServicesApi } from './helpers/serviceList';

const SITE_COLOR = '#6f3cc3';
const PERSONAL_COLOR = '#00A870';
const FAILURE_MESSAGE = '示例消息标记失败，请稍后重试';
const SITE_LOGO = `data:image/svg+xml,${encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="40" height="40" viewBox="0 0 40 40"><rect width="40" height="40" rx="8" fill="#6f3cc3"/><path d="M11 10h18v5H16v4h11v5H16v6h-5z" fill="white"/></svg>')}`;
const pageErrors = new WeakMap<Page, string[]>();

test.beforeEach(async ({ page }) => {
  const errors: string[] = [];
  pageErrors.set(page, errors);
  page.on('pageerror', (error) => errors.push(error.message));
});

test.afterEach(async ({ page }) => {
  expect(pageErrors.get(page), '主题与设置操作不应出现运行时异常').toEqual([]);
});

/** 仅模拟真实接口；品牌、主题和消息状态均由应用自己的入口处理。 */
async function mockShellApi(page: Page, markAllFailureStatus?: number) {
  await mockServicesApi(page);
  let brandColor = SITE_COLOR;
  let failureStatus = markAllFailureStatus;
  let markAllRequests = 0;

  await page.route('**/api/v2/site/config', (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          site_name: '主题回归示例站点',
          site_logo: SITE_LOGO,
          brand_primary_color: brandColor,
          brand_radius: '8',
        },
      },
    }),
  );
  await page.route('**/api/v2/client/notifications/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.endsWith('/unread-count')) {
      return route.fulfill({ json: { code: 0, data: { count: 1 } } });
    }
    if (url.pathname.endsWith('/feed')) {
      return route.fulfill({
        json: {
          code: 0,
          data: {
            unread_count: 1,
            list: [
              {
                id: 'message-e2e-9001',
                raw_id: 9001,
                source: 'message',
                type: 'order_paid',
                type_label: '示例通知',
                title: '主题回归的虚构消息',
                summary: '此消息只用于自动化回归，不对应真实订单。',
                link: null,
                read: false,
                created_at: null,
              },
            ],
          },
        },
      });
    }
    if (url.pathname.endsWith('/mark-all-read')) {
      expect(route.request().method()).toBe('POST');
      markAllRequests += 1;
      if (failureStatus !== undefined) {
        return route.fulfill({
          status: failureStatus,
          json: { code: 50000, message: FAILURE_MESSAGE, data: {} },
        });
      }
      return route.fulfill({ json: { code: 0, data: {} } });
    }
    return route.fulfill({ json: { code: 0, data: {} } });
  });

  return {
    setBrandColor: (color: string) => {
      brandColor = color;
    },
    succeedMarkAll: () => {
      failureStatus = undefined;
    },
    markAllRequests: () => markAllRequests,
  };
}

async function readSettings(page: Page) {
  return page.evaluate(async () => {
    // 只观测真实 Vite 模块里的 store，所有写操作仍通过用户界面或站点接口进行。
    const modulePath = '/src/store/modules/setting.ts';
    const { getSettingStore } = await import(modulePath);
    const setting = getSettingStore();
    return {
      mode: setting.mode,
      displayMode: setting.displayMode,
      displaySideMode: setting.displaySideMode,
      brandTheme: setting.brandTheme,
      siteBrandColor: setting.siteBrandColor,
      brandThemeOverridden: setting.brandThemeOverridden,
      persisted: JSON.parse(window.localStorage.getItem('setting') || '{}'),
    };
  });
}

async function readInbox(page: Page) {
  return page.evaluate(async () => {
    const modulePath = '/src/domains/content/useInbox.ts';
    const { useInbox } = await import(modulePath);
    const inbox = useInbox();
    return { count: inbox.unreadCount.value, read: inbox.feedItems.value.map((item: { read: boolean }) => item.read) };
  });
}

async function openSettings(page: Page) {
  await page.getByRole('button', { name: '系统设置', exact: true }).click();
  const drawer = page.locator('.setting-drawer-container');
  await expect(drawer).toBeVisible();
  return drawer;
}

async function expectMode(page: Page, mode: 'light' | 'dark') {
  await expect(page.locator('html')).toHaveAttribute('theme-mode', mode === 'dark' ? 'dark' : '');
  if (mode === 'dark') await expect(page.locator('body')).toHaveAttribute('arco-theme', 'dark');
  else await expect(page.locator('body')).not.toHaveAttribute('arco-theme', 'dark');
  await expect(page.locator('.side-nav-menu')).toHaveClass(new RegExp(`arco-menu-${mode}`));
  await expect(page.locator('.console-header-bar')).toHaveAttribute('data-theme', mode);
  await expect.poll(() => readSettings(page)).toMatchObject({ mode: 'auto', displayMode: mode, displaySideMode: mode });
  const palette = generate(SITE_COLOR, { list: true, dark: mode === 'dark' }).map(getRgbStr);
  await expect
    .poll(() =>
      page.evaluate(() => {
        const style = window.getComputedStyle(document.body);
        return Array.from({ length: 10 }, (_, index) => style.getPropertyValue(`--primary-${index + 1}`).trim());
      }),
    )
    .toEqual(palette);
  await expect(page.locator('#turaidc-console-arco-brand-theme')).toHaveCount(1);
}

test('跟随系统实际切换 Arco 调色板、正文和菜单主题，刷新继续生效', async ({ page }) => {
  await page.emulateMedia({ colorScheme: 'light' });
  await mockShellApi(page);
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', SITE_COLOR);
  const drawer = await openSettings(page);
  await drawer.getByRole('radio', { name: '跟随系统', exact: true }).locator('..').click();
  await expectMode(page, 'light');
  await page.emulateMedia({ colorScheme: 'dark' });
  await expectMode(page, 'dark');
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expectMode(page, 'dark');
  await page.emulateMedia({ colorScheme: 'light' });
  await expectMode(page, 'light');
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: false });
});

test('打开设置与切换语言不把站点品牌误记为个人配色', async ({ page }) => {
  await mockShellApi(page);
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  await expect
    .poll(() => readSettings(page))
    .toMatchObject({
      brandTheme: SITE_COLOR,
      siteBrandColor: SITE_COLOR,
      brandThemeOverridden: false,
    });
  const drawer = await openSettings(page);
  await expect(drawer.locator('.setting-theme-follow')).toHaveCount(0);
  for (const [label, lang] of [
    ['繁體中文（台灣）', 'zh-TW'],
    ['繁體中文（香港）', 'zh-HK'],
    ['English', 'en-US'],
  ]) {
    await drawer
      .locator('.setting-language-radio')
      .getByRole('radio', { name: label, exact: true })
      .locator('..')
      .click();
    await expect(page.locator('html')).toHaveAttribute('lang', lang);
    await expect
      .poll(() => readSettings(page))
      .toMatchObject({
        brandTheme: SITE_COLOR,
        brandThemeOverridden: false,
        persisted: { brandThemeOverridden: false },
      });
  }
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('lang', 'en-US');
  await expect(page.locator('html')).toHaveAttribute('theme-color', SITE_COLOR);
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: false });
});

test('点击与站点同色的预设不因大小写差异建立个人覆盖', async ({ page }) => {
  const mock = await mockShellApi(page);
  mock.setBrandColor(PERSONAL_COLOR.toLowerCase());
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', PERSONAL_COLOR.toLowerCase());
  const drawer = await openSettings(page);
  await drawer
    .locator('.setting-layout-color-group')
    .filter({ has: page.locator('input[value="#00A870"]') })
    .click();
  await expect(drawer.locator('input[type="radio"][value="#00A870"]')).toBeChecked();
  await expect
    .poll(() => readSettings(page))
    .toMatchObject({
      brandTheme: PERSONAL_COLOR.toLowerCase(),
      brandThemeOverridden: false,
    });
  mock.setBrandColor(SITE_COLOR);
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', SITE_COLOR);
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: false });
});

test('站点品牌更新保留个人选择，恢复跟随后应用最新站点色', async ({ page }) => {
  const mock = await mockShellApi(page);
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', SITE_COLOR);
  const drawer = await openSettings(page);
  await drawer
    .locator('.setting-layout-color-group')
    .filter({ has: page.locator('input[value="#00A870"]') })
    .click();
  await expect(page.locator('html')).toHaveAttribute('theme-color', PERSONAL_COLOR.toLowerCase());
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: true });

  const nextSiteColor = '#e34d59';
  mock.setBrandColor(nextSiteColor);
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect
    .poll(() => readSettings(page))
    .toMatchObject({
      brandTheme: PERSONAL_COLOR.toLowerCase(),
      siteBrandColor: nextSiteColor,
      brandThemeOverridden: true,
    });
  await expect(page.locator('html')).toHaveAttribute('theme-color', PERSONAL_COLOR.toLowerCase());
  const reopened = await openSettings(page);
  await expect(reopened.locator('input[type="radio"][value="#00A870"]')).toBeChecked();
  await reopened.locator('.setting-theme-follow').getByText('跟随站点品牌色', { exact: true }).click();
  await expect(page.locator('html')).toHaveAttribute('theme-color', nextSiteColor);
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: false });
  await expect(reopened.locator('.setting-theme-follow')).toHaveCount(0);
  mock.setBrandColor('#0594fa');
  await page.reload({ waitUntil: 'domcontentloaded' });
  await expect(page.locator('html')).toHaveAttribute('theme-color', '#0594fa');
  await expect.poll(() => readSettings(page)).toMatchObject({ brandThemeOverridden: false });
});

test('通栏品牌与多标签不被遮挡，隐藏顶栏后恢复侧栏品牌并释放占位', async ({ page }, testInfo) => {
  await mockShellApi(page);
  await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
  const brand = page.locator('.header-logo-container');
  const logo = brand.locator('img');
  await expect(logo).toBeVisible();
  const drawer = await openSettings(page);
  await drawer.locator('.arco-form-item').filter({ hasText: '展示多标签Tab页' }).getByRole('switch').click();
  await drawer.locator('.arco-drawer-close-btn').click();
  await expect(drawer).toBeHidden();

  const tabs = page.locator('.turaidc-console-arco-layout-tabs-nav');
  await expect(tabs).toBeVisible();
  const headerBox = await page.locator('.console-header-bar').boundingBox();
  const tabBox = await tabs.boundingBox();
  const brandBox = await brand.boundingBox();
  const menuBox = await page.locator('.side-nav-menu').boundingBox();
  expect(headerBox).not.toBeNull();
  expect(tabBox?.y).toBeGreaterThanOrEqual(headerBox!.y + headerBox!.height - 1);
  expect(menuBox?.y).toBeGreaterThanOrEqual(brandBox!.y + brandBox!.height - 1);
  await expect(page.locator('.console-header-bar')).toHaveJSProperty('offsetHeight', 50);
  await page.screenshot({ path: testInfo.outputPath('Arco品牌侧栏与多标签.png'), fullPage: true });

  await page.getByRole('button', { name: '收起侧栏', exact: true }).click();
  await expect.poll(async () => (await page.locator('.side-nav-shell').boundingBox())?.width).toBe(64);
  await expect(logo).toBeVisible();
  await page.getByRole('button', { name: '展开侧栏', exact: true }).click();
  await expect.poll(async () => (await page.locator('.side-nav-shell').boundingBox())?.width).toBe(200);

  const reopened = await openSettings(page);
  await reopened.locator('.arco-form-item').filter({ hasText: '显示顶栏' }).getByRole('switch').click();
  await reopened.locator('.arco-drawer-close-btn').click();
  await expect(page.locator('.console-layout-header')).toHaveCount(0);
  await expect(page.locator('.side-nav-brand img')).toBeVisible();
  await expect.poll(async () => (await tabs.boundingBox())?.y).toBe(0);
  const contentSize = await page.locator('.turaidc-console-arco-layout').evaluate((element) => ({
    height: element.clientHeight,
    viewport: window.innerHeight,
  }));
  expect(contentSize.height).toBe(contentSize.viewport);
  await page.screenshot({ path: testInfo.outputPath('Arco隐藏顶栏释放占位.png'), fullPage: true });
});

for (const failureStatus of [200, 500]) {
  test(`全部已读遇到 ${failureStatus === 200 ? '业务' : 'HTTP'} 失败保留弹层和未读状态，只提示一次并允许重试`, async ({
    page,
  }) => {
    const mock = await mockShellApi(page, failureStatus);
    await page.goto('/client/services', { waitUntil: 'domcontentloaded' });
    await page.getByRole('button', { name: '站内信', exact: true }).click();
    await expect(page.locator('.inbox-item--unread')).toHaveCount(1);
    await page.getByRole('button', { name: '全部已读', exact: true }).click();
    const dialog = page.getByRole('dialog', { name: '全部标记已读', exact: true });
    await expect(dialog).toBeVisible();
    const confirm = dialog.getByRole('button', { name: '确认', exact: true });
    await confirm.click();
    await expect.poll(mock.markAllRequests).toBe(1);
    await expect(dialog).toBeVisible();
    await expect(confirm).not.toHaveClass(/arco-btn-loading/);
    await expect(page.locator('.arco-message').filter({ hasText: FAILURE_MESSAGE })).toHaveCount(1);
    await expect(page.getByText('已全部标记为已读', { exact: true })).toHaveCount(0);
    await expect.poll(() => readInbox(page)).toEqual({ count: 1, read: [false] });

    mock.succeedMarkAll();
    await confirm.click();
    await expect(dialog).toBeHidden();
    await expect.poll(mock.markAllRequests).toBe(2);
    await expect(page.getByText('已全部标记为已读', { exact: true })).toBeVisible();
    await expect.poll(() => readInbox(page)).toEqual({ count: 0, read: [true] });
  });
}
