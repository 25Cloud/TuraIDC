import { expect, test } from '@playwright/test';

test('快快实例使用普通电源动作和原样直连链接，不开放强制关机', async ({ page }) => {
  const officialUrl = 'https://console.example.test/launch?ticket=fixture%2Bk%3D';
  await page.addInitScript(() => {
    localStorage.setItem('client_token', 'fixture-client');
    localStorage.setItem('client_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/client/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (path.endsWith('/auth/info')) return respond({ id: 1, name: '测试用户', is_verified: 1 });
    if (path.endsWith('/services/42')) {
      return respond({
        service: {
          id: 42,
          name: '快快测试实例',
          status: 1,
          console_template: 'compute',
          machine_category: { key: 'cloud', label: '云服务器' },
          product: { id: 10, name: '快快测试实例', type: 'cloud_server' },
          upstream: { host_id: 'kk-Console7', status: 'Active' },
          runtime: { power_state: 'on' },
          actions: { power: true, module_status: true, reinstall: true, available: ['on', 'off', 'reboot'] },
        },
      });
    }
    if (path.endsWith('/vnc')) return respond({ url: officialUrl, launch_mode: 'external' });
    if (path.endsWith('/console/capabilities')) return respond({ supported: true, areas: [] });
    return respond({});
  });
  await page.goto('/client/services/42');
  await page.getByRole('button', { name: '更多', exact: true }).click();
  const forceOff = page.locator('.arco-dropdown-option').filter({ hasText: /^强制关机$/ });
  await expect(forceOff).toHaveClass(/arco-dropdown-option-disabled/);
  await page.keyboard.press('Escape');
  await page.getByRole('tab', { name: 'VNC 控制台', exact: true }).click();
  await page.locator('.vnc-toolbar button').first().click();
  await expect(page.locator('a.vnc-empty')).toHaveAttribute('href', officialUrl);
  await expect(page.locator('iframe.vnc-frame')).toHaveCount(0);
});

test('快快控制台按已绑定实例展示监控、安全组、磁盘快照与升级提示', async ({ page }) => {
  const writes: Array<{ path: string; body: Record<string, unknown> }> = [];
  await page.addInitScript(() => {
    localStorage.setItem('client_token', 'fixture-client');
    localStorage.setItem('client_last_active_at', String(Date.now()));
  });
  await page.route('**/api/v2/client/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    const respond = (data: unknown) => route.fulfill({ json: { code: 0, data } });
    if (path.endsWith('/auth/info')) return respond({ id: 1, name: '测试用户', is_verified: 1 });
    if (path.endsWith('/services/42')) {
      return respond({
        service: {
          id: 42,
          name: '快快测试实例',
          status: 1,
          console_template: 'compute',
          billing_cycle: 'monthly',
          machine_category: { key: 'cloud', label: '云服务器' },
          product: { id: 10, name: '快快测试实例', type: 'cloud_server' },
          upstream: { host_id: 'kk-Console7', status: 'Active' },
          runtime: { power_state: 'on' },
          actions: { upgrade: true, power: true, available: ['on', 'off'] },
        },
      });
    }
    if (path.endsWith('/console/capabilities')) {
      return respond({
        supported: true,
        fetchable: false,
        areas: [],
        snapshot_supported: true,
        monitor_supported: true,
      });
    }
    if (path.endsWith('/upgrades')) {
      return respond({
        options: [
          {
            product_id: 15,
            name: '4 核 / 8 GB',
            requires_restart: true,
            renew_price: '156.00',
            billing_cycles: ['monthly'],
          },
        ],
      });
    }
    if (path.endsWith('/upgrades/quotes')) return respond({ quote: { amount_total: '26.80' } });
    if (path.endsWith('/security-groups')) {
      return respond({
        supported: true,
        host_type: 'instance',
        groups: [{ id: 7, name: '当前安全组（只读）', is_applied: true, can_view: false, can_delete: false }],
      });
    }
    if (path.endsWith('/monitor/batch')) return respond({ supported: true, charts: [], message: '暂无监控数据' });
    if (
      route.request().method() === 'POST' &&
      (path.endsWith('/snapshots') || path.endsWith('/snapshot-policies/actions'))
    ) {
      writes.push({ path, body: route.request().postDataJSON() });
      return respond({ message: '已提交' });
    }
    if (path.endsWith('/snapshots')) {
      return respond({
        supported: true,
        can_create: true,
        disks: [{ key: 'root-test', name: '系统盘 · 40 GB' }],
        snapshots: [{ id: 13, name: '变更前快照', disk_name: '系统盘', status: '可用' }],
        backups: [],
        policies:
          writes.length === 3
            ? undefined
            : [
                {
                  id: 'asp-test',
                  name: '每日备份',
                  weekdays: [1, 2],
                  hours: [2],
                  keep_days: 7,
                  overwrite: false,
                  disks: [],
                },
              ],
      });
    }
    return respond({});
  });
  await page.goto('/client/services/42');
  await page.getByRole('tab', { name: '监控信息', exact: true }).click();
  await page.getByRole('tab', { name: '安全组', exact: true }).click();
  await expect(page.getByText(/切换安全组前请先关机/)).toBeVisible();
  await page.getByRole('tab', { name: '快照/备份', exact: true }).click();
  await expect(page.getByText('变更前快照', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '关联磁盘' }).click();
  await expect.poll(() => writes.length).toBe(1);
  expect(writes[0].body).toEqual({ action: 'attach', policy_id: 'asp-test', disk_key: 'root-test' });
  await page.getByRole('button', { name: '新建', exact: true }).click();
  const dialog = page.getByRole('dialog', { name: '新建快照 / 备份', exact: true });
  await dialog.locator('input').first().fill('测试快照');
  await dialog.getByRole('button', { name: '创建' }).click();
  await expect.poll(() => writes.length).toBe(2);
  expect(writes[1].body).toMatchObject({ type: 'snap', name: '测试快照', disk_key: 'root-test', keep_days: 7 });
  await page.getByRole('button', { name: '新建策略' }).click();
  const policy = page.locator('.arco-modal').filter({ hasText: '每周执行日' });
  await policy.locator('input').first().fill('每日备份');
  await policy.locator('.arco-modal-footer .arco-btn-primary').click();
  await expect.poll(() => writes.length).toBe(3);
  expect(writes[2].body).toMatchObject({
    action: 'create',
    name: '每日备份',
    hours: [2],
    keep_days: 7,
    overwrite: false,
  });
  await expect(page.getByText(/自动快照策略读取失败/)).toBeVisible();
  await expect(page.getByRole('button', { name: '新建', exact: true })).toBeEnabled();
  await expect(page.getByText('变更前快照', { exact: true })).toBeVisible();
  await page.getByRole('button', { name: '更多', exact: true }).click();
  await page.getByText('规格升级', { exact: true }).click();
  await expect(page.getByText(/重启后生效.*156.00/)).toBeVisible();
  await expect(page.locator('.upgrade-total-line')).toContainText('26.80');
});
