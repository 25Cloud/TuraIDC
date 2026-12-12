import type { Page, Route } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 服务列表的多 IP 展示。
 *
 * 背景：列表接口的 upstream 原本只有 dedicated_ip，多 IP 实例（IPv6 段、额外 IPv4）
 * 其余地址在「我的服务」里根本看不到，用户只能进详情页才发现。现在卡片与表格
 * 都在主 IP 旁给出 +N 入口，弹层里逐条可复制。
 */

const USER_INFO = {
  id: 1,
  name: 'e2e 多IP用户',
  nickname: 'e2e 多IP用户',
  email: 'multi-ip@example.com',
  phone: '13800000001',
  cash_balance: '0.00',
  is_verified: 1,
};

const DEDICATED = '2408:871a:b000:2:0:1:0:28d';
const ASSIGNED: string[] = ['2408:871a:b000:2:0:1:0:295', '2408:871a:b000:2:0:1:0:294', '2408:871a:b000:2:0:1:0:293'];

const MULTI_IP_SERVICE = {
  id: 501,
  name: '襄阳IPV6云 2H2G3M',
  custom_service_name: '',
  status: 1,
  billing_cycle: 'monthly',
  expires_at: '2027-06-01 00:00:00',
  auto_renew: 1,
  product: { type_label: '云服务器', group_name: '襄阳', console_template: 'default' },
  upstream: { dedicated_ip: DEDICATED, assigned_ips: ASSIGNED, os: 'ubuntu 22.04' },
  specs: [] as unknown[],
  remark: '',
};

const SINGLE_IP_SERVICE = {
  ...MULTI_IP_SERVICE,
  id: 502,
  name: '单IP实例',
  upstream: { dedicated_ip: '203.0.113.9', assigned_ips: [] as string[], os: 'debian 12' },
};

async function mockServicesApi(page: Page) {
  await page.addInitScript(() => {
    window.localStorage.setItem('client_token', 'multi-ip-token');
    window.localStorage.setItem('client_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/client/**', async (route: Route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond(USER_INFO);
    }

    if (url.pathname.endsWith('/services/grouped-overview')) {
      return respond({ total: 2, category_total: 1, list: [], catalog_types: [] });
    }

    if (url.pathname.endsWith('/services')) {
      const list = [MULTI_IP_SERVICE, SINGLE_IP_SERVICE];

      return respond({ list, total: list.length, page: 1, page_size: 10 });
    }

    return respond({});
  });
}

test.describe('服务列表多 IP 展示', () => {
  test.skip(({ browserName }) => browserName !== 'chromium', '断点与交互断言，只跑 chromium');

  test('多 IP 实例显示 +N 入口，弹层列出全部地址且可复制', async ({ page }) => {
    await mockServicesApi(page);
    await page.goto('/client/services');

    // 主 IP 仍然显示
    await expect(page.getByText(DEDICATED, { exact: false }).first()).toBeVisible({ timeout: 20_000 });

    // 附加 3 个 → 入口显示 +3
    const moreButton = page.locator('.service-ip-more, .service-table-ip button', { hasText: '+3' }).first();
    await expect(moreButton).toBeVisible({ timeout: 10_000 });

    await moreButton.click();

    const dialog = page.locator('.t-dialog').filter({ hasText: DEDICATED }).first();
    await expect(dialog).toBeVisible({ timeout: 10_000 });

    // 主 IP + 全部附加 IP 都要在弹层里出现
    for (const ip of [DEDICATED, ...ASSIGNED]) {
      await expect(dialog.getByText(ip, { exact: false }).first()).toBeVisible();
    }

    // 主 IP 有标识
    await expect(dialog.locator('.ip-dialog-item').first()).toContainText('主 IP');
    // 每一行都可复制
    await expect(dialog.locator('.ip-dialog-copy')).toHaveCount(4);
  });

  test('单 IP 实例不显示多 IP 入口', async ({ page }) => {
    await mockServicesApi(page);
    await page.goto('/client/services');

    await expect(page.getByText('203.0.113.9', { exact: false }).first()).toBeVisible({ timeout: 20_000 });

    // 单 IP 卡片所在容器内不应出现 +N 按钮
    const singleCardButton = page.locator('.service-ip-more').filter({ hasText: '+' });
    const count = await singleCardButton.count();

    // 页面上只可能有多 IP 那一个入口
    expect(count).toBeLessThanOrEqual(1);
  });
});
