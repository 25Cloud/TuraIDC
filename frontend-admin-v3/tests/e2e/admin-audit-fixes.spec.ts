import { Buffer } from 'node:buffer';

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 走查缺陷修复回归（管理端 + 展示层兜底）。
 *
 * 对应本轮走查确认的 5 项：
 *  1. 媒体库记录指向的文件在磁盘上已不存在时，卡片显示「文件缺失」占位而不是裂图；
 *  2. 工单历史消息正文被整段 HTML 转义过，展示层解码 + 净化后按富文本渲染；
 *  3. 标签页标题跟随路由（「{页面标题} - 管理后台」）；
 *  4. 面包屑首项固定为「管理后台」而不是父路由的「仪表盘」；
 *  5. 窄视口商品目录默认卡片视图；代理折扣表在窄视口给出横滑提示。
 */

const PNG = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
  'base64',
);

const MEDIA_URL = (name: string) => `https://api.25y.cn/media/${name}`;

/** 5 条文件已缺失（404）+ 2 条正常，与线上 media_files 现状一致 */
const MEDIA_LIST = [
  {
    id: 1201,
    filename: 'favicon.png',
    path: '/media/img_ok1.png',
    url: MEDIA_URL('img_ok1.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 18534,
    created_at: '2026-11-29 13:24:36',
  },
  {
    id: 1202,
    filename: 'logo.png',
    path: '/media/img_ok2.png',
    url: MEDIA_URL('img_ok2.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 25293,
    created_at: '2026-11-29 13:24:30',
  },
  {
    id: 1203,
    filename: 'logo.png',
    path: '/media/img_gone1.png',
    url: MEDIA_URL('img_gone1.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 25293,
    created_at: '2026-11-22 13:24:53',
  },
  {
    id: 1204,
    filename: 'favicon.png',
    path: '/media/img_gone2.png',
    url: MEDIA_URL('img_gone2.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 18534,
    created_at: '2026-11-22 13:24:45',
  },
  {
    id: 1205,
    filename: 'qrcode.jpg',
    path: '/media/img_gone3.png',
    url: MEDIA_URL('img_gone3.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 651059,
    created_at: '2026-08-19 19:52:44',
  },
  {
    id: 1206,
    filename: 'favicon.png',
    path: '/media/img_gone4.png',
    url: MEDIA_URL('img_gone4.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 18534,
    created_at: '2026-08-19 19:52:21',
  },
  {
    id: 1207,
    filename: 'logo.png',
    path: '/media/img_gone5.png',
    url: MEDIA_URL('img_gone5.png'),
    type: 'image',
    mime_type: 'image/png',
    size: 25293,
    created_at: '2026-08-19 19:52:17',
  },
];

const ESCAPED_DOC =
  '&lt;!DOCTYPE html&gt;\n&lt;html&gt;\n&lt;head&gt;&lt;/head&gt;\n&lt;body&gt;\n&lt;p&gt;您好，是老站转移新站吗&lt;/p&gt;\n&lt;ul&gt;&lt;li&gt;原站点：old.example.com&lt;/li&gt;&lt;/ul&gt;\n&lt;/body&gt;\n&lt;/html&gt;';

const TICKET = {
  id: 1,
  user_id: 7,
  department: 'support',
  subject: '走查工单-HTML 转义正文',
  priority: 3,
  status: 3,
  created_at: '2025-04-26 17:59:16',
  updated_at: '2025-04-26 18:26:59',
  user: { id: 7, nickname: '咕咕摆烂真菌', display_name: '咕咕摆烂真菌', email: 'audit@example.com' },
  assignee: null as Record<string, unknown> | null,
  replies: [
    {
      id: 901,
      ticket_id: 1,
      user_id: 0,
      content: ESCAPED_DOC,
      is_staff: 1,
      sender_name: '上游客服',
      attachments: [] as Array<Record<string, unknown>>,
      recalled: false,
      created_at: '2025-04-26 18:25:12',
    },
    {
      id: 902,
      ticket_id: 1,
      user_id: 7,
      content: '是的',
      is_staff: 0,
      sender_name: '咕咕摆烂真菌',
      attachments: [] as Array<Record<string, unknown>>,
      recalled: false,
      created_at: '2025-04-26 18:25:56',
    },
  ],
};

const PRODUCT_ROWS = [
  {
    id: 101,
    name: '标准云服务器',
    display_name: '标准云服务器',
    product_type: 'cloud_server',
    product_type_label: '云服务器',
    first_product_group_id: 11,
    first_product_group_name: '计算',
    effective_product_group_full_name: '计算 / 通用型',
    status: 1,
    monthly_price: 88,
    primary_price: { cycle: 'monthly', amount: '88.00' },
    stock: 12,
    active_services_count: 4,
    lifecycle_status: 'active',
  },
];

async function mockAdminApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route) => {
    const url = new URL(route.request().url());
    const path = url.pathname;
    const reply = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, message: '操作成功', data }) });

    if (path.endsWith('/auth/info')) {
      return reply({ admin: { id: 1, username: 'audit', nickname: 'audit', permissions: ['*'] } });
    }
    if (path.endsWith('/media-files')) {
      return reply({ list: MEDIA_LIST, total: MEDIA_LIST.length, page: 1, page_size: 24 });
    }
    if (path.endsWith('/tickets/admin-users')) return reply({ list: [] });
    if (path.endsWith('/tickets/1/replies')) {
      return reply({ list: TICKET.replies, total: TICKET.replies.length, page: 1, page_size: 100 });
    }
    if (path.endsWith('/tickets/1')) {
      const { replies: _replies, ...ticket } = TICKET;
      return reply({ ticket });
    }
    if (path.endsWith('/tickets')) return reply({ list: [], total: 0, page: 1, page_size: 20 });
    if (path.endsWith('/product-types')) {
      return reply({
        list: [{ value: 'cloud_server', label: '云服务器', usage_count: 1, first_product_group_id: 11 }],
      });
    }
    if (path.endsWith('/product-groups/tree')) {
      return reply({
        tree: [
          {
            id: 11,
            name: '计算',
            label: '计算',
            level: 1,
            product_type: 'cloud_server',
            first_product_group_id: 11,
            first_product_group_code: 'cloud_server',
            first_product_group_name: '计算',
            effective_product_group_id: 11,
            effective_product_group_level: 1,
            group_path: '计算',
            has_children: false,
            direct_products_count: 1,
            children: [],
          },
        ],
        total: 1,
      });
    }
    if (path.endsWith('/products/summary')) {
      return reply({
        groups_total: 1,
        root_groups_total: 1,
        sub_groups_total: 0,
        products_total: 1,
        products_active: 1,
      });
    }
    if (path.endsWith('/products')) {
      return reply({ list: PRODUCT_ROWS, total: PRODUCT_ROWS.length, page: 1, page_size: 20 });
    }
    if (path.endsWith('/agent-groups')) {
      return reply({
        list: [
          {
            id: 1,
            name: '金牌代理',
            code: 'gold',
            status: 1,
            default_discount_rate: 90,
            sort_order: 0,
            remark: '',
            updated_at: '2026-10-01 10:00:00',
          },
          {
            id: 2,
            name: '普通代理',
            code: 'normal',
            status: 1,
            default_discount_rate: 100,
            sort_order: 1,
            remark: '',
            updated_at: '2026-10-02 10:00:00',
          },
        ],
        total: 2,
      });
    }
    if (path.endsWith('/product-discount-groups')) {
      return reply({
        list: [{ id: 11, name: '标准云服务器', code: 'std', min_discount_rate: 60, cost_rate: 40, status: 1 }],
        total: 1,
      });
    }
    if (path.endsWith('/agent-group-discounts')) {
      return reply([
        { id: 11, name: '标准云服务器', min_discount_rate: 60, discounts: [{ agent_group_id: 1, discount_rate: 88 }] },
      ]);
    }

    return reply({ list: [], total: 0, page: 1, page_size: 20 });
  });

  // 媒体缩略图：确定性返回 404 / 1x1 PNG，不依赖外网
  await page.route('**/media/**', async (route) => {
    const name = new URL(route.request().url()).pathname.split('/').pop() || '';
    if (name.includes('gone')) {
      return route.fulfill({ status: 404, contentType: 'text/plain', body: 'not found' });
    }
    return route.fulfill({ status: 200, contentType: 'image/png', body: PNG });
  });
}

async function seedSession(page: Page, { showBreadcrumb = false } = {}) {
  await page.addInitScript((breadcrumb) => {
    window.localStorage.setItem('admin_token', 'audit-fixes-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
    if (breadcrumb) {
      window.localStorage.setItem('setting', JSON.stringify({ showBreadcrumb: true }));
    }
  }, showBreadcrumb);
}

test.describe('走查缺陷修复回归', () => {
  test('媒体库：文件缺失的媒体显示占位，不出现裂图', async ({ page }) => {
    await seedSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/content/media-library', { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.media-thumb__missing').first()).toBeVisible({ timeout: 15000 });
    await expect(page.locator('.media-thumb__missing')).toHaveCount(5);
    await expect(page.locator('.media-thumb__missing').first()).toHaveText('文件缺失');

    // 裂图判定：已加载完成但 naturalWidth 为 0 的图片数必须为 0
    const broken = await page.evaluate(
      () =>
        Array.from(document.querySelectorAll<HTMLImageElement>('.media-preview img')).filter(
          (img) => img.complete && img.naturalWidth === 0,
        ).length,
    );
    expect(broken).toBe(0);
    // 正常的 2 条仍然出图
    const loaded = await page.evaluate(
      () =>
        Array.from(document.querySelectorAll<HTMLImageElement>('.media-preview img')).filter(
          (img) => img.naturalWidth > 0,
        ).length,
    );
    expect(loaded).toBe(2);
  });

  test('工单详情：转义的 HTML 正文按富文本渲染，纯文本不受影响', async ({ page }) => {
    await seedSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/ticket-conversations/1', { waitUntil: 'domcontentloaded' });

    const richBubbles = page.locator('.message-content--rich');
    await expect(richBubbles).toHaveCount(1, { timeout: 15000 });

    // 还原出可读正文与列表结构
    await expect(richBubbles.first()).toContainText('您好，是老站转移新站吗');
    await expect(richBubbles.first().locator('ul li').first()).toContainText('原站点：old.example.com');

    // 任何气泡里都不该再有实体字符残留
    const entityLeft = await page.evaluate(() =>
      Array.from(document.querySelectorAll('.message-content')).some((el) => (el.textContent || '').includes('&lt;')),
    );
    expect(entityLeft).toBe(false);

    // 纯文本消息照旧
    await expect(page.locator('.message-content').filter({ hasText: '是的' }).first()).toBeVisible();
  });

  test('标签页标题与面包屑首项按路由生成', async ({ page }) => {
    await seedSession(page, { showBreadcrumb: true });
    await mockAdminApi(page);
    await page.goto('/admin/users', { waitUntil: 'domcontentloaded' });

    await expect(page).toHaveTitle('用户列表 - 管理后台', { timeout: 15000 });

    const crumbs = page.locator('.tdesign-breadcrumb .t-breadcrumb__item');
    await expect(crumbs).toHaveCount(2);
    await expect(crumbs.nth(0)).toHaveText('管理后台');
    await expect(crumbs.nth(1)).toHaveText('用户列表');

    // 仪表盘自身不重复出现「管理后台 / 仪表盘」
    await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });
    await expect(page).toHaveTitle('仪表盘 - 管理后台');
    await expect(page.locator('.tdesign-breadcrumb .t-breadcrumb__item')).toHaveCount(1);
  });

  test('商品目录：窄视口默认卡片、宽视口默认列表', async ({ page }, testInfo) => {
    const narrow = testInfo.project.name !== 'desktop';

    await seedSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/products', { waitUntil: 'domcontentloaded' });

    if (narrow) {
      await expect(page.locator('.product-card-view .product-record-card').first()).toBeVisible({ timeout: 15000 });
      await expect(page.locator('.table-scroll .t-table')).toHaveCount(0);
      // 切换按钮仍在：改回列表后行内操作仍可用
      await page.getByRole('button', { name: '列表式' }).click();
      await expect(page.locator('.table-scroll .t-table')).toBeVisible();
      return;
    }

    await expect(page.locator('.table-scroll .t-table')).toBeVisible({ timeout: 15000 });
    await expect(page.locator('.product-card-view .product-record-card')).toHaveCount(0);
  });

  test('品牌正文色与白底对比度达到 AA（≥4.5）', async ({ page }) => {
    await seedSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/dashboard', { waitUntil: 'domcontentloaded' });

    // 品牌色在全站既当背景也当文字（文字按钮/链接/选中 tab），这里直接量：
    // 页面根元素上实际生效的 --td-brand-color 与白底的对比度。
    // tvision-color 的第 6 档曾把 #165dff 提亮成 #326bff（4.48），两端因此各挂 200+ 节点。
    const brand = await page.evaluate(() => {
      const value = getComputedStyle(document.documentElement).getPropertyValue('--td-brand-color').trim();
      return value;
    });
    expect(brand).toMatch(/^#([0-9a-f]{6})$/i);

    const contrast = await page.evaluate((hex) => {
      const clean = hex.replace('#', '');
      const channels = [0, 2, 4].map((i) => Number.parseInt(clean.slice(i, i + 2), 16) / 255);
      const [r, g, b] = channels.map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));
      const luminance = 0.2126 * r + 0.7152 * g + 0.0722 * b;
      return 1.05 / (luminance + 0.05);
    }, brand);

    expect(contrast).toBeGreaterThanOrEqual(4.5);
  });

  test('代理折扣：窄视口用卡片而非横滑表格，横滑提示不出现', async ({ page }, testInfo) => {
    const narrow = testInfo.project.name !== 'desktop';

    await seedSession(page);
    await mockAdminApi(page);
    await page.goto('/admin/agent-discounts', { waitUntil: 'domcontentloaded' });

    // 这条用例原本断言「窄屏给出左右滑动提示」——那是窄屏用表格时期的设计。
    // 实测窄屏表格 920px 宽、容器 340px，6 列只能看到 3 列，折扣率/备注要横滑三屏才看得到，
    // 与全站其它列表页「窄屏用卡片」不一致。已改为窄屏走卡片，因此断言随之改为：
    // 窄屏不出现横滑提示、卡片区可见。
    const hint = page.locator('.table-scroll-hint').first();

    if (narrow) {
      await expect(hint).toBeHidden();
      await expect(page.locator('.agent-group-card-list').first()).toBeVisible({ timeout: 15000 });
      return;
    }

    // 桌面默认列表视图：有表格、无横滑提示
    await expect(hint).toBeHidden();
    await expect(page.locator('.table-scroll').first()).toBeVisible();
  });
});
