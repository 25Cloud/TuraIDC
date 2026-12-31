import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 服务实例详情「顶部信息卡片」结构与布局回归。
 *
 * 线上反馈三条：内容在宽屏贴左、右侧大片留白；窄屏左侧空、右侧溢出；
 * 卡片里有个默认展开、点了也不多出信息的折叠开关；「查看用户」在两个位置重复出现。
 *
 * 成因：卡片正文沿用旧版「左信息 + 右操作」的 flex + space-between 约定，
 * 而新版面板只有一个块级子元素，于是按内容宽度收缩；折叠与重复按钮是信息架构重排的残留。
 * 这里钉住四点，避免重排再次回退：
 *  1) 卡片内容铺满正文宽度（不是按内容收缩）；
 *  2) 卡片内不得残留折叠开关；
 *  3) 「查看用户」全页只出现一次；
 *  4) 卡片自身不产生横向溢出（窄屏网格不得撑破容器）。
 */

const USER_ID = 1;
const SERVICE_ID = 3885;
const DETAIL_PATH = `/v2/admin/users/${USER_ID}/services/${SERVICE_ID}`;

/**
 * 从语言包读按钮文案，而不是把中文写死在断言里：
 * 页面语言随浏览器偏好自适应，写死中文会在别的语言环境整片变红，
 * 且与「是否重复渲染」这个被测逻辑无关。
 */
function viewUserText(): string {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  const dict = JSON.parse(fs.readFileSync(file, 'utf8')) as {
    services: { index: { viewUser: string } };
  };
  return dict.services.index.viewUser;
}

function viewInvoiceText(): string {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  const dict = JSON.parse(fs.readFileSync(file, 'utf8')) as {
    services: { console: { viewInvoice: string } };
  };
  return dict.services.console.viewInvoice;
}

/** 概览与头部共用的字段标签（主机名 / 公网 IP），同样从语言包读，不写死中文。 */
function consoleLabel(key: 'hostname' | 'publicIp' | 'publicIpLabel'): string {
  const here = path.dirname(fileURLToPath(import.meta.url));
  const file = path.resolve(here, '../../src/locales/lang/zh_CN.json');
  const dict = JSON.parse(fs.readFileSync(file, 'utf8')) as {
    services: { console: Record<string, string> };
  };
  return dict.services.console[key];
}

/** 预置 admin 会话，避免路由守卫跳转登录页。 */
async function seedAdminSession(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'service-header-layout-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });
}

/** 云主机实例详情：走通用控制台，顶部卡片即 ServiceHeaderPanel。 */
function cloudServiceDetail(): Record<string, unknown> {
  return {
    id: SERVICE_ID,
    name: '云服务器-01',
    custom_service_name: '云服务器-01',
    combined_display_name: '标准云服务器',
    product_display_name: '标准云服务器',
    product: { id: 10, name: '标准云服务器', type: 'vps', type_label: '云服务器', display_name: '标准云服务器' },
    machine_category: { key: 'cloud', label: '云服务器' },
    console_template: 'default',
    status: 1,
    status_label: '运行中',
    billing_cycle: 'monthly',
    billing_cycle_label: '月付',
    amount: '58.00',
    expires_at: '2026-11-01 00:00:00',
    // 独立 IP 实例：实例主机名在 domain（srv056469099 这种），
    // 连接地址在 connection.hostname 里就是 IP，两者不能混用。
    domain: 'srv-test-host',
    connection: { hostname: '203.0.113.10', dedicated_ip: '203.0.113.10', internal_ip: '', port: 0 },
    upstream: { provider_key: 'zjmf', host_id: 168, status: 'active', admin_url: '' },
    actions: { refresh: true, module_status: true, power: true },
    user: { id: USER_ID, username: 'demo-user', email: 'demo@example.com' },
    invoice: { id: 9001, invoice_no: 'INV202612270001', status: 1 },
    // 规格块：后端只下发有中文标签的真实规格（上游内部元字段已在
    // ServiceTransformService::resolveFallbackSpecLabel 过滤掉）
    specs: [
      { key: 'node', label: '节点', value: '枣庄' },
      { key: 'os', label: '操作系统', value: 'Ubuntu24.04_x64' },
      { key: 'cpu', label: 'CPU', value: '32核' },
      { key: 'memory', label: '内存', value: '32G' },
      { key: 'system_disk_size', label: '系统盘', value: 'Lin80G,Win90G' },
      { key: 'bw', label: '带宽', value: '30Mbps' },
    ],
  };
}

/** 接管控制台所需的实例详情、连接、能力与票据接口。 */
async function mockDetailApi(page: Page) {
  await page.route('**/api/v2/admin/**', async (route) => {
    const pathname = new URL(route.request().url()).pathname.replace(/^\/api/, '');
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'cerbo', nickname: 'cerbo', permissions: ['*'] } });
    }
    if (pathname === DETAIL_PATH) return respond(cloudServiceDetail());
    if (pathname === `${DETAIL_PATH}/connection`) {
      return respond({ connection: cloudServiceDetail().connection as Record<string, unknown> });
    }
    if (pathname === `${DETAIL_PATH}/remote-status`) return respond({});
    if (pathname === `${DETAIL_PATH}/console/capabilities`) {
      return respond({ supported: false, fetchable: false });
    }
    if (pathname === `${DETAIL_PATH}/console/tickets`) return respond({ ticket: 'ticket-1' });
    if (pathname === `/v2/admin/users/${USER_ID}/invoices/9001`) {
      return respond({
        invoice: { id: 9001, invoice_no: 'INV202612270001', status: 1 },
        payments: [],
        items: [],
        logs: [],
      });
    }

    return respond({});
  });
}

test('顶部信息卡片铺满正文、无折叠、查看用户不重复、不横向溢出', async ({ page }) => {
  await seedAdminSession(page);
  await mockDetailApi(page);
  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });

  const cardBody = page.locator('.console-header-card .t-card__body');
  const cardInner = page.locator('.console-header-card .console-header-body');
  await expect(cardInner, '顶部卡片内容应当渲染').toBeVisible();

  // 比的是「正文内容宽度」而不是 border-box 宽度：窄屏内边距在 390px 下占比很大，
  // 用含内边距的宽度做分母会把正常铺满误判成收缩。
  const widthCheck = await cardBody.evaluate((element) => {
    const style = getComputedStyle(element);
    const contentWidth =
      element.clientWidth - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight);
    const inner = element.firstElementChild as HTMLElement | null;
    return { contentWidth, innerWidth: inner ? inner.getBoundingClientRect().width : 0 };
  });
  expect(widthCheck.contentWidth, '卡片正文应有可用宽度').toBeGreaterThan(0);
  expect(
    widthCheck.innerWidth,
    `卡片内容必须铺满正文宽度（inner=${widthCheck.innerWidth} content=${widthCheck.contentWidth}）：` +
      '明显窄于正文说明又退回了按内容收缩（宽屏右侧留白）',
  ).toBeGreaterThan(widthCheck.contentWidth * 0.98);

  await expect(
    page.locator('.console-header-card .t-collapse'),
    '次级信息已改为平铺，卡片内不应再有折叠开关',
  ).toHaveCount(0);

  await expect(page.getByRole('button', { name: viewUserText() }), '「查看用户」全页只应出现一次').toHaveCount(1);

  const cardOverflow = await page.locator('.console-header-card').evaluate((element) => ({
    scroll: element.scrollWidth,
    client: element.clientWidth,
  }));
  expect(
    cardOverflow.scroll,
    `卡片不应横向溢出（scrollWidth=${cardOverflow.scroll} > clientWidth=${cardOverflow.client}）`,
  ).toBeLessThanOrEqual(cardOverflow.client + 1);
});

test('实例顶部可从成交价直达原账单抽屉', async ({ page }) => {
  await seedAdminSession(page);
  await mockDetailApi(page);
  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });

  const invoiceButton = page.getByRole('button', { name: viewInvoiceText() });
  await expect(invoiceButton).toHaveCount(1);
  await invoiceButton.click();

  await expect.poll(() => new URL(page.url()).searchParams.get('tab')).toBe('invoices');
  await expect.poll(() => new URL(page.url()).searchParams.get('invoice')).toBe('9001');
  const invoiceDrawer = page.locator('.t-drawer').filter({ hasText: '账单详情' }).first();
  await expect(invoiceDrawer).toBeVisible();
  await expect(page.getByText('INV202612270001')).toBeVisible();
});

test('头部与概览「主机名」展示实例 domain，连接信息仍展示连接地址 IP', async ({ page }) => {
  await seedAdminSession(page);
  await mockDetailApi(page);
  await page.goto(`/admin/services/${SERVICE_ID}?user=${USER_ID}`, { waitUntil: 'domcontentloaded' });

  const hostLabel = consoleLabel('hostname');

  // 头部识别区：独立 IP 实例的连接地址是 IP，但「主机名」必须显示实例自己的域名。
  const headerHostname = page.locator('.console-header-card .detail-cell').filter({ hasText: hostLabel }).first();
  await expect(headerHostname, '头部应展示「主机名」字段').toBeVisible();
  await expect(headerHostname.locator('.detail-cell-value strong')).toHaveText('srv-test-host');
  await expect(headerHostname, '头部主机名不能显示成连接地址里的 IP').not.toContainText('203.0.113.10');

  // 头部原有的连接地址字段（公网 IP：）保持不变，仍按连接口径显示 IP。
  const addressLabel = consoleLabel('publicIpLabel');
  const headerAddress = page.locator('.console-header-card .detail-cell').filter({ hasText: addressLabel }).first();
  await expect(headerAddress).toBeVisible();
  await expect(headerAddress).toContainText('203.0.113.10');

  // 概览基本信息里的「主机名」与头部同口径。
  const overviewCell = page.locator('.console-overview-grid .detail-cell').filter({ hasText: hostLabel }).first();
  await expect(overviewCell, '概览应展示「主机名」字段').toBeVisible();
  await expect(overviewCell).toContainText('srv-test-host');
  await expect(overviewCell, '概览主机名不能显示成连接地址里的 IP').not.toContainText('203.0.113.10');

  // 连接信息区域保留原有连接口径：独立 IP 直接在「公网 IP」里展示 IP。
  const connectionCell = page.locator('.console-overview-grid .connection-ip-cell');
  await expect(connectionCell).toBeVisible();
  await expect(connectionCell).toContainText(consoleLabel('publicIp'));
  await expect(connectionCell).toContainText('203.0.113.10');
});
