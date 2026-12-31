import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

/**
 * 服务控制台「实例概览」信息密度对齐上游面板。
 *
 * 使用按接口字段结构构造的虚构样本，字段含义：
 * - `connection.port = 0`：上游 host.port 为空，前端兜底显示 22（前提是有登录用户名）
 * - `upstream.os = "97"`：这是上游的系统 **ID**，真实系统名在 `specs` 里 `key === 'os'` 的 value
 * - `traffic.usage_percent = 57.7`：进度条百分比
 * - `actions.reinstall`：操作系统行「重装系统」入口的开关
 * - `actions.password_reset`：登录密码行「重置密码」入口的开关
 *
 * 本用例只验证只读展示：点击重装 / 重置只允许打开对话框，不得下发任何写操作（下面用请求记录断言）。
 */
import { BASE_DETAIL, mockClientApi, SERVICE_ID } from './helpers/serviceOverview';

const osCellValue = (page: Page) => page.locator('.os-cell__value');
const portCell = (page: Page) => page.locator('.credential-grid .detail-cell').filter({ hasText: '端口' });

test.describe('服务控制台 · 实例概览（虚构样本）', () => {
  test('运行状态刷新确认删除后，详情标签覆盖旧的运行状态', async ({ page }) => {
    const mock = await mockClientApi(page);
    let releaseConnection!: () => void;
    const delayedConnection = new Promise<void>((resolve) => {
      releaseConnection = resolve;
    });
    await page.route(`**/api/v2/client/services/${SERVICE_ID}/connection`, async (route) => {
      await delayedConnection;
      await route.fallback();
    });
    await page.route(`**/api/v2/client/services/${SERVICE_ID}/runtime`, (route) =>
      route.fulfill({
        json: {
          code: 0,
          data: {
            runtime: {
              status: 4,
              status_label: '已删除',
              upstream: { status: 'deleted' },
              runtime: { power_label: '运行中' },
            },
          },
        },
      }),
    );
    await page.goto(`/client/services/${SERVICE_ID}`);
    await expect(page.locator('.console-instance-header').getByText('已删除', { exact: true })).toBeVisible();

    // 让携带旧详情快照的附加连接请求确定晚于最新运行状态返回。
    const lateHostname = 'late-connection.e2e.example.com';
    mock.setConnection({ hostname: lateHostname });
    const connectionResponse = page.waitForResponse((response) =>
      response.url().endsWith(`/services/${SERVICE_ID}/connection`),
    );
    releaseConnection();
    await (await connectionResponse).finished();
    // 连接信息已渲染，证明晚到回包已被应用，状态仍须保留最新结果。
    await expect(page.locator('.credential-grid')).toContainText(lateHostname);
    await expect(page.locator('.console-instance-header').getByText('已删除', { exact: true })).toBeVisible();
    const instanceCell = page.locator('.detail-cell').filter({ has: page.getByText('实例状态', { exact: true }) });
    await expect(instanceCell).toContainText('已删除');
    await expect(instanceCell).not.toContainText('运行中');
    expect(mock.writes).toEqual([]);
  });

  test('流量：显示用量百分比进度条，保留「已用 / 总量」与购买入口', async ({ page }) => {
    await mockClientApi(page);
    await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });

    const trafficCell = page.locator('.traffic-cell');
    await expect(trafficCell).toBeVisible();

    // 文字部分保持原样
    await expect(trafficCell).toContainText('577.02G / 1000G');

    // 进度条来自 traffic.usage_percent
    await expect(trafficCell.locator('.arco-progress')).toBeVisible();
    await expect(trafficCell).toContainText('流量已用 57.7%');

    // 「购买流量包」按钮仍在（点击走既有 TrafficPackageDialog，这里不点，避免打接口）
    await expect(page.getByRole('button', { name: '购买流量包' })).toBeVisible();
  });

  test('操作系统：显示 specs 里的真实系统名，而不是上游 os ID', async ({ page }) => {
    await mockClientApi(page);
    await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(page.locator('.os-cell__name')).toHaveText('Debian-12.1-x64');
    // upstream.os = "97" 是 ID，不能出现在操作系统这一格里
    await expect(osCellValue(page)).not.toContainText('97');
  });

  test('重装系统在操作系统行、重置密码在密码行，点开都只有对话框、不下发任何写操作', async ({ page }) => {
    const mock = await mockClientApi(page);
    await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });

    // 重装系统：操作系统那一行
    const osCell = page.locator('.os-cell');
    const reinstallButton = osCell.getByRole('button', { name: '重装系统' });
    await expect(reinstallButton).toBeVisible();

    // 重置密码：登录密码那一行（紧贴密码值与复制按钮）
    const passwordCell = page.locator('.credential-password-value');
    const resetButton = passwordCell.getByRole('button', { name: '重置密码' });
    await expect(resetButton).toBeVisible();

    // 两个入口不串行：OS 行不再有「重置密码」，密码行也不该有「重装系统」
    await expect(osCell.getByRole('button', { name: '重置密码' })).toHaveCount(0);
    await expect(passwordCell.getByRole('button', { name: '重装系统' })).toHaveCount(0);

    await reinstallButton.click();
    const reinstallDialog = page.getByRole('dialog', { name: '重装系统', exact: true });
    await expect(reinstallDialog).toBeVisible();
    await reinstallDialog.getByRole('button', { name: '取消' }).click();
    await expect(reinstallDialog).toBeHidden();

    await resetButton.click();
    const resetDialog = page.getByRole('dialog', { name: '重置实例密码', exact: true });
    await expect(resetDialog).toBeVisible();
    await resetDialog.getByRole('button', { name: '取消' }).click();
    await expect(resetDialog).toBeHidden();

    // 全程只有读请求：没有重装提交、没有密码重置、没有开关机
    expect(mock.writes).toEqual([]);
  });

  test('随机生成强密码符合实例要求，两次输入保持同步且不会提交', async ({ page }) => {
    const mock = await mockClientApi(page);
    await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });
    await page.locator('.credential-password-value').getByRole('button', { name: '重置密码' }).click();
    const dialog = page.getByRole('dialog', { name: '重置实例密码', exact: true });
    const generate = dialog.getByRole('button', { name: '随机生成强密码' });
    const inputs = dialog.locator('input[type="password"]');
    await expect(inputs).toHaveCount(2);

    let previous = '';
    for (let i = 0; i < 2; i += 1) {
      await generate.click();
      const password = await inputs.first().inputValue();
      expect(password.length).toBe(16);
      expect(new Set(password).size).toBe(16);
      expect(/^[\w!@#*+=-]+$/.test(password)).toBe(true);
      expect([/[A-Z]/, /[a-z]/, /\d/, /[!@#*_+=-]/].every((rule) => rule.test(password))).toBe(true);
      expect(password !== previous && password === (await inputs.last().inputValue())).toBe(true);
      previous = password;
    }

    await dialog.getByRole('button', { name: '取消' }).click();
    await expect(dialog).toBeHidden();
    expect(mock.writes).toEqual([]);
  });

  test('魔方云重装提交只显示回执，实例总览跟随主控任务状态', async ({ page }) => {
    await mockClientApi(page);
    const servicePath = `/services/${SERVICE_ID}`;
    const apiPath = `**/api/v2/client${servicePath}`;
    const receipt = '重装请求已发送，主控尚未确认，请稍后在实例页面查看状态';
    const idle = '主控当前没有正在执行的重装任务';
    const running = '重装系统中';
    let task: 'idle' | 'running' | 'unknown' = 'idle';
    let statusUnavailable = false;
    let canSubmit = true;
    let submissions = 0;
    let statusReads = 0;
    const detail = () => ({
      ...BASE_DETAIL,
      actions: { ...BASE_DETAIL.actions, module_status: true, reinstall: canSubmit },
      upstream: { ...BASE_DETAIL.upstream, host_id: 99 },
      runtime: { power_label: task === 'running' ? '任务处理中' : '运行中' },
    });
    await page.route(`${apiPath}`, (route) => route.fulfill({ json: { code: 0, data: { service: detail() } } }));
    await page.route(`${apiPath}?refresh=1`, (route) =>
      route.fulfill({ json: { code: 0, data: { service: detail() } } }),
    );
    await page.route(`${apiPath}/runtime`, (route) =>
      route.fulfill({ json: { code: 0, data: { runtime: { runtime: detail().runtime } } } }),
    );
    await page.route(`${apiPath}/reinstallations/options`, (route) =>
      route.fulfill({ json: { code: 0, data: { os: [{ os_id: '12', name: 'Debian 12', group_name: 'Linux' }] } } }),
    );
    await page.route(`${apiPath}/reinstallations`, (route) => {
      expect(route.request().method()).toBe('POST');
      expect(route.request().postDataJSON()).toEqual({ os_id: '12' });
      submissions++;
      return route.fulfill({ json: { code: 0, data: { status: 'queued', message: receipt } } });
    });
    await page.route(`${apiPath}/module-status?*`, (route) => {
      const type = new URL(route.request().url()).searchParams.get('type');
      if (type === 'reinstall') {
        statusReads++;
        if (statusUnavailable) return route.fulfill({ status: 503, json: { code: 503, message: '上游暂不可用' } });
      }
      const description = task === 'running' ? running : task === 'idle' ? idle : '主控暂未返回重装状态';
      return route.fulfill({
        json: {
          code: 0,
          data:
            type === 'reinstall'
              ? { status: task, description, available: true, progress: null, raw: { scope: 'reinstall_task' } }
              : {},
        },
      });
    });

    await page.goto(`/client${servicePath}`);
    const taskCell = page.locator('.detail-cell').filter({ has: page.getByText('重装状态', { exact: true }) });
    const instanceCell = page.locator('.detail-cell').filter({ has: page.getByText('实例状态', { exact: true }) });
    const button = page.locator('.os-cell').getByRole('button', { name: '重装系统' });
    await expect(taskCell).toContainText(idle);
    const readsBeforeSubmit = statusReads;
    await button.click();
    await page.getByRole('button', { name: '提交重装', exact: true }).click();
    await page.getByRole('button', { name: '确认重装', exact: true }).click();
    await expect(page.getByText(receipt, { exact: true })).toBeVisible();
    await expect.poll(() => statusReads).toBeGreaterThan(readsBeforeSubmit);
    await expect(taskCell).toContainText(idle);
    await expect(instanceCell).toContainText('运行中');
    await expect(page.getByText(running, { exact: true })).toHaveCount(0);

    task = 'running';
    canSubmit = false;
    await page.reload();
    await expect(taskCell).toContainText(running);
    await expect(instanceCell).toContainText('任务处理中');
    await expect(button).toHaveCount(0);

    const sync = page.getByRole('button', { name: '状态同步', exact: true });
    canSubmit = true;
    statusUnavailable = true;
    await sync.click();
    await expect(taskCell).toContainText('重装状态暂不可用');
    await expect(button).toBeDisabled();

    statusUnavailable = false;
    task = 'idle';
    await sync.click();
    await expect(taskCell).toContainText(idle);
    await expect(instanceCell).toContainText('运行中');
    await expect(button).toBeEnabled();
    await expect(page.getByText('重装完成', { exact: true })).toHaveCount(0);

    task = 'unknown';
    await sync.click();
    await expect(taskCell).toContainText('主控暂未返回重装状态');
    expect(submissions).toBe(1);
  });

  test('端口：connection.port 为 0 且有用户名时兜底显示 22，没有用户名时仍为 --', async ({ page }) => {
    const mock = await mockClientApi(page);
    await page.goto(`/client/services/${SERVICE_ID}`, { waitUntil: 'domcontentloaded' });

    await expect(portCell(page)).toContainText('22');

    // 反例：上游既没端口也没有登录用户名 → 不猜，保持 --
    mock.setConnection({ username: '' });
    await page.reload({ waitUntil: 'domcontentloaded' });

    await expect(portCell(page)).toContainText('--');
  });
});

test('实例标题、页签和概要按可用宽度排版，窄屏仍能查看全部地址', async ({ page }, testInfo) => {
  const mock = await mockClientApi(page);
  mock.setConnection({ assigned_ips: ['203.0.113.11', '2001:db8:1234:5678:abcd:ffff:1234:5678'] });
  await page.setViewportSize({ width: 1912, height: 956 });
  await page.goto(`/client/services/${SERVICE_ID}`);
  const header = page.locator('.console-instance-header');
  const overview = page.locator('.instance-overview');
  const tab = page.getByRole('tab', { name: '概要', exact: true });
  await expect(header.locator('h1')).toHaveText(BASE_DETAIL.name);
  await expect(header.getByRole('button', { name: 'VNC 控制台' })).toHaveCount(0);
  await expect(header).toHaveJSProperty('offsetHeight', 51);
  await expect(header.locator('.console-address')).toContainText('203.0.113.10');
  await expect(header.getByRole('button', { name: '更多' })).toHaveJSProperty('offsetHeight', 30);
  await expect(tab).toHaveJSProperty('offsetHeight', 30);
  await expect(tab).toHaveCSS('font-size', '14px');
  await expect(tab).toHaveCSS('font-weight', '600');
  await expect(overview).toHaveJSProperty('offsetWidth', 1360);
  await expect(overview.locator('.instance-package')).toHaveCSS('background-image', /instance-package/);
  await expect(overview.getByRole('switch')).toHaveJSProperty('offsetHeight', 16);
  await expect(overview.locator('.instance-summary > section')).toHaveCount(3);
  await overview.getByRole('button', { name: '隐藏密码' }).click();
  await expect(overview.locator('.credential-password-text')).toHaveText('••••••••');
  await expect(overview.getByRole('button', { name: '显示密码' })).toBeVisible();
  // 离开密码提示框，避开左上角全局菜单的悬停触发区。
  await header.locator('h1').hover();
  for (const width of [1440, 1224, 960, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    await expect(overview).toBeVisible();
    const columns = await overview
      .locator('.instance-summary')
      .evaluate((el) => getComputedStyle(el).gridTemplateColumns.split(' ').length);
    if (width >= 1224) expect(columns).toBe(3);
    if (width <= 390) {
      expect(columns).toBe(1);
      await expect(tab).toHaveJSProperty('offsetHeight', 44);
      await expect(header.getByRole('button', { name: '我的实例' })).toHaveJSProperty('offsetHeight', 44);
    }
    await expectDetailFits(page);
    if (width === 1440 || width === 390) {
      await page.screenshot({ path: testInfo.outputPath(`云服务器概要-${width}.png`) });
    }
  }
  await overview.locator('.connection-ip-cell').getByRole('button', { name: '查看全部' }).click();
  const modal = page.getByRole('dialog', { name: '公网 IP' });
  await expect(modal.locator('.ip-dialog-item')).toHaveCount(3);
  await expect(modal).toContainText('2001:db8:1234:5678:abcd:ffff:1234:5678');
  await modal.getByRole('button', { name: '关闭', exact: true }).last().click();
  await expect(modal).toBeHidden();
  expect(mock.writes).toEqual([]);
});

async function expectDetailFits(page: Page) {
  // 标题栏和页签延伸到工作区内边距，页面宽度以实际滚动容器和内容面板为准。
  const overflow = await page
    .locator('html, body, main, .console-content, .instance-sheet, .monitor-card, .monitor-actions')
    .evaluateAll((elements) => elements.filter((el) => el.scrollWidth > el.clientWidth + 1).map((el) => el.className));
  expect(overflow).toEqual([]);
}

test('概要复用预热监控，切换到完整监控不重发请求，切换时间段重新获取', async ({ page }, testInfo) => {
  const mock = await mockClientApi(page);
  const ranges: string[] = [];
  await page.route(`**/services/${SERVICE_ID}/monitor/batch**`, (route) => {
    const range = new URL(route.request().url()).searchParams.get('range') || '';
    ranges.push(range);
    const charts = ['CPU', '内存', '磁盘', '网络'].map((label, index) => ({
      type: String(index),
      label,
      chart: {
        unit: '%',
        list: [10, 40, 20, 30, 75, 46, 52].map((value, i) => ({
          time: `12:0${i}`,
          value: value + index,
          display_value: `${value + index}%`,
        })),
      },
    }));
    return route.fulfill({ json: { code: 0, data: { charts, supported: true } } });
  });
  await page.goto(`/client/services/${SERVICE_ID}`);
  const section = page.locator('.monitor-section');
  await expect(section.getByRole('img')).toHaveCount(3);
  await section.scrollIntoViewIfNeeded();
  await page.screenshot({ path: testInfo.outputPath('概要监控.png') });
  await section.getByRole('button', { name: '查看全部' }).click();
  await expect(page.getByRole('tab', { name: '监控信息' })).toBeFocused();
  await expect(section.getByRole('img')).toHaveCount(4);
  expect(ranges).toEqual(['3h']);
  await section.getByText('24 小时', { exact: true }).click();
  await expect.poll(() => ranges).toEqual(['3h', '24h']);
  await page.setViewportSize({ width: 320, height: 720 });
  await expect(section.getByText('30 天', { exact: true })).toBeVisible();
  await expectDetailFits(page);
  await section
    .getByRole('img')
    .first()
    .hover({ position: { x: 1, y: 48 } });
  await expect(section.locator('.monitor-tooltip')).toContainText('10%');
  await expectDetailFits(page);
  expect(mock.writes).toEqual([]);
});

for (const template of ['cdn', 'virtualhost']) {
  test(`面板型实例 ${template} 保留备注与续费，隐藏计算操作和监控`, async ({ page }) => {
    const mock = await mockClientApi(page);
    await page.route(`**/api/v2/client/services/${SERVICE_ID}`, (route) =>
      route.fulfill({
        json: { code: 0, data: { service: { ...BASE_DETAIL, console_template: template, remark: '测试备注' } } },
      }),
    );
    await page.goto(`/client/services/${SERVICE_ID}`);
    const header = page.locator('.console-instance-header');
    await expect(header).toContainText('测试备注');
    await expect(header.getByRole('switch')).toBeVisible();
    await expect(header.getByRole('button', { name: /关机|开机|重启|更多|VNC/ })).toHaveCount(0);
    await expect(page.getByRole('tab', { name: /监控信息|VNC/ })).toHaveCount(0);
    await expect(page.locator('.console-overview-grid')).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expectDetailFits(page);
    expect(mock.writes).toEqual([]);
  });
}

test('允许远程连接的实例保留单行操作栏，快捷入口只定位到 VNC 页签', async ({ page }) => {
  const mock = await mockClientApi(page);
  const requests: string[] = [];
  await page.route(`**/api/v2/client/services/${SERVICE_ID}`, (route) =>
    route.fulfill({
      json: {
        code: 0,
        data: {
          service: {
            ...BASE_DETAIL,
            status_label: '运行中',
            actions: { ...BASE_DETAIL.actions, module_status: true, vnc: true },
          },
        },
      },
    }),
  );
  page.on('request', (request) => {
    if (new URL(request.url()).pathname.endsWith('/vnc')) requests.push(request.url());
  });
  await page.setViewportSize({ width: 1224, height: 900 });
  await page.goto(`/client/services/${SERVICE_ID}`);
  const header = page.locator('.console-instance-header');
  await expect(header.locator('.console-address')).toContainText('203.0.113.10');
  await expect(header).toHaveJSProperty('offsetHeight', 51);
  await header.getByRole('button', { name: 'VNC 控制台' }).click();
  await expect(page.getByRole('tab', { name: 'VNC 控制台' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('.vnc-toolbar')).toBeVisible();
  expect(requests).toEqual([]);
  expect(mock.writes).toEqual([]);
});
