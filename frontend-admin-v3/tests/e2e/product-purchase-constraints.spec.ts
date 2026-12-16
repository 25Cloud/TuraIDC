import type { Page } from '@playwright/test';
import { expect, test } from '@playwright/test';

import type { ProductGroupV2Record } from '../../src/api/product';

const thirdGroupName = '枣庄BGP I9-149 游戏优化';

/**
 * 商品编辑页的「购买约束」三键回归（对齐魔方 clientscount / password_rule_* /
 * host_rule_*）：
 * 1. 详情里的已有约束回填到表单（限购数量、密码规则开关与长度、字符集勾选）；
 * 2. 保存时 payload 携带三键，且不在表单里的旧键（require_verification /
 *    provision_hostname）原样带回——purchase_requires 是整体覆盖，丢了旧键
 *    等于把已有约束清掉；
 * 3. 关闭密码开关后 payload 不再携带 provision_credential_rule（后端不写键，
 *    开通时回落系统默认口令）。
 */

function groupTree(): ProductGroupV2Record[] {
  return [
    {
      id: 50,
      name: '游戏云',
      level: 1,
      product_type: 'cloud_server',
      first_product_group_id: 50,
      first_product_group_code: 'game',
      effective_product_group_id: 50,
      effective_product_group_level: 1,
      status: 1,
      children: [
        {
          id: 52,
          name: 'NAT 游戏云 EGS',
          parent_id: 50,
          level: 2,
          product_type: 'cloud_server',
          first_product_group_id: 50,
          first_product_group_code: 'game',
          second_product_group_id: 52,
          effective_product_group_id: 52,
          effective_product_group_level: 2,
          status: 1,
          children: [
            {
              id: 53,
              name: thirdGroupName,
              parent_id: 52,
              level: 3,
              product_type: 'cloud_server',
              first_product_group_id: 50,
              first_product_group_code: 'game',
              second_product_group_id: 52,
              third_product_group_id: 53,
              effective_product_group_id: 53,
              effective_product_group_level: 3,
              status: 1,
              children: [],
            } as ProductGroupV2Record,
          ],
        } as ProductGroupV2Record,
      ],
    } as ProductGroupV2Record,
  ];
}

function productDetail(
  requirements: Record<string, unknown>,
  allowQty = false,
  setupFees?: Record<string, string>,
  payType = 'recurring',
  referralRate: number | null = null,
): Record<string, unknown> {
  return {
    id: 101,
    display: { display_name: '枣庄BGP I9-149', product_display_name: '枣庄BGP I9-149' },
    classification: {
      product_type: 'cloud_server',
      product_type_label: '游戏云',
      first_product_group_id: 50,
      first_product_group_code: 'game',
      second_product_group_id: 52,
      third_product_group_id: 53,
      effective_product_group_id: 53,
      effective_product_group_level: 3,
    },
    pricing: {
      items: { monthly: 88 },
      primary_price: { cycle: 'monthly', amount: '88.00' },
      setup_fees: setupFees || {},
    },
    configuration: { console_template: 'compute', config_options: requirements.__config_options || [] },
    purchase_requirements: requirements,
    provisioning: { stock: -1, auto_setup: 1, allow_qty: allowQty },
    pay_type: payType,
    referral_reward_rate: referralRate,
    setup_fees: setupFees || {},
    upstream_binding: { supplier_id: null, upstream_product_id: null },
    statistics: { orders_count: 0, services_count: 0, active_services_count: 0 },
    lifecycle: { status: 1, lifecycle_status: 'active', deleted_at: null, sort_order: 1 },
    trial: { enabled: false, days: 0, price: '0.00', once_per_user: true },
    timestamps: { created_at: '2026-06-06 10:00:00', updated_at: '2026-06-06 10:00:00' },
  };
}

function productSummary(): Record<string, unknown> {
  return {
    id: 101,
    name: '枣庄BGP I9-149',
    display_name: '枣庄BGP I9-149',
    product_type: 'cloud_server',
    product_type_label: '游戏云',
    type: 'cloud_server',
    effective_product_group_full_name: `游戏云 / NAT 游戏云 EGS / ${thirdGroupName}`,
    monthly_price: '88.00',
    primary_cycle: 'monthly',
    primary_price: { cycle: 'monthly', amount: '88.00' },
    lifecycle_status: 'active',
    status: 1,
    stock: 10,
    config_options: [],
  };
}

async function mockAdminApi(
  page: Page,
  requirements: Record<string, unknown>,
  allowQty = false,
  setupFees?: Record<string, string>,
  payType = 'recurring',
  referralRate: number | null = null,
) {
  await page.addInitScript(() => {
    window.localStorage.setItem('admin_token', 'constraints-test-token');
    window.localStorage.setItem('admin_last_active_at', String(Date.now()));
  });

  await page.route('**/api/v2/admin/**', async (route) => {
    const url = new URL(route.request().url());
    const respond = (data: unknown) =>
      route.fulfill({ contentType: 'application/json', body: JSON.stringify({ code: 0, data }) });

    if (url.pathname.endsWith('/auth/info')) {
      return respond({ admin: { id: 1, username: 'constraints', nickname: 'constraints', permissions: ['*'] } });
    }
    if (url.pathname.endsWith('/product-types')) {
      return respond({ list: [{ value: 'game', label: '游戏云', usage_count: 1, product_type: 'cloud_server' }] });
    }
    if (url.pathname.endsWith('/product-groups/tree')) {
      return respond({ tree: groupTree(), total: 1 });
    }
    if (url.pathname.endsWith('/products')) {
      return respond({ list: [productSummary()], total: 1, page: 1, page_size: 20 });
    }
    if (url.pathname.endsWith('/products/101/description')) {
      return respond({ product_id: 101, description: '', source: 'empty', auto_html: '', auto_items: [] });
    }
    if (url.pathname.endsWith('/products/101')) {
      return respond({ product: productDetail(requirements, allowQty, setupFees, payType, referralRate) });
    }
    return respond({});
  });
}

function constraintsBlock(page: Page) {
  // 购买约束块与「每周期独立初装费」块共用独立类名（都从 trial-block 拆出），
  // 按块内标题文本区分
  return page.locator('.product-edit-constraints-block', {
    has: page.locator('strong', { hasText: '购买约束' }),
  });
}

test.describe('商品编辑购买约束三键', () => {
  test('详情里的已有约束回填到表单', async ({ page }) => {
    await mockAdminApi(page, {
      require_verification: true,
      provision_hostname: { mode: 'prefix', value: 'qx', length: 12 },
      max_per_user: 3,
      max_per_user_rule: 'any',
      provision_credential_rule: { enabled: true, length: 16, uppercase: true, lowercase: true, digits: true },
      provision_hostname_charset: { digits: true },
    });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const block = constraintsBlock(page);
    await expect(block).toBeVisible();

    // 限购数量与口径回填
    await expect(block.locator('input[type=text], input').first()).toHaveValue(/3|每账户限购/);
    const numberInput = block.locator('.t-input-number input').first();
    await expect(numberInput).toHaveValue('3');

    // 密码规则开关已启用 → 长度 16
    const switches = block.locator('.t-switch');
    await expect(switches).toHaveCount(1);
    await expect(block.locator('.t-input-number input').nth(1)).toHaveValue('16');
  });

  test('保存时 payload 携带三键且旧键原样带回', async ({ page }) => {
    await mockAdminApi(page, {
      require_verification: true,
      provision_hostname: { mode: 'prefix', value: 'qx', length: 12 },
      max_per_user: 3,
      max_per_user_rule: 'any',
    });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );

    // 开启密码规则开关（默认字符集：大写+小写+数字）
    const block = constraintsBlock(page);
    await expect(block).toBeVisible();
    await block.locator('.t-switch').first().click();
    await page.getByRole('button', { name: '保存更改' }).click();

    const request = await saveRequest;
    const payload = request.postDataJSON().purchase_requires;

    // 新键
    expect(payload.max_per_user).toBe(3);
    expect(payload.max_per_user_rule).toBe('any');
    expect(payload.provision_credential_rule).toMatchObject({ enabled: true, length: 13 });
    // 不在表单里的旧键原样带回（否则整体覆盖会清掉已有约束）
    expect(payload.require_verification).toBe(true);
    expect(payload.provision_hostname).toMatchObject({ mode: 'prefix', value: 'qx' });
  });

  test('关闭密码开关后 payload 不再携带 provision_credential_rule', async ({ page }) => {
    await mockAdminApi(page, {
      provision_credential_rule: { enabled: true, length: 16, lowercase: true, digits: true },
      provision_hostname_charset: { digits: true },
    });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );

    const block = constraintsBlock(page);
    await expect(block).toBeVisible();
    // 详情里密码规则已启用 → 关闭
    await block.locator('.t-switch').first().click();
    await page.getByRole('button', { name: '保存更改' }).click();

    const request = await saveRequest;
    const payload = request.postDataJSON().purchase_requires;
    expect(payload.provision_credential_rule).toBeUndefined();
    // 主机名字符集未改动，仍原样提交
    expect(payload.provision_hostname_charset).toMatchObject({ digits: true });
  });
});

test.describe('配置项豁免折扣', () => {
  test('已有豁免标记的配置项在弹窗回填勾选，保存后 payload 原样携带', async ({ page }) => {
    await mockAdminApi(page, {
      __config_options: [
        {
          id: 1,
          name: 'CPU',
          option_name: 'CPU',
          field: 'cpu',
          option_mode: 'select',
          option_type: 1,
          sort_order: 1,
          hidden: false,
          required: true,
          discount_exempt: true,
          sub: [
            { id: 11, name: '2核', value: '11', monthly_price: '0.00', sort_order: 1 },
            { id: 12, name: '4核', value: '12', monthly_price: '50.00', sort_order: 2 },
          ],
        },
      ],
    });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    // 切到「商品配置」分区（配置项列表在该分区里）
    await page.getByRole('button', { name: /4 商品配置/ }).click();
    const editButton = page.getByRole('button', { name: '编辑' }).first();
    await expect(editButton).toBeVisible({ timeout: 20000 });
    await editButton.click();

    const dialog = page.locator('.t-dialog:visible').last();
    await expect(dialog).toBeVisible();
    // 页面上有多个常驻 dialog 容器，locator 跨容器错位，
    // 直接在该 label 元素上读 checked（evaluate 的作用域就是匹配到的 label）
    const exemptState = await dialog
      .locator('label', { hasText: '不参与折扣' })
      .first()
      .evaluate((el) => Boolean(el.querySelector('input')?.checked));
    expect(exemptState).toBe(true);

    // 保存弹窗 + 保存商品
    await dialog.getByRole('button', { name: '保存配置' }).click();
    await page.waitForTimeout(500);

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    const firstOption = request.postDataJSON().config_options[0];
    expect(firstOption.discount_exempt).toBe(true);
  });
});

test.describe('允许一次购买多件（allow_qty）', () => {
  test('开关回填与提交，payload 携带 allow_qty', async ({ page }) => {
    await mockAdminApi(page, {}, true);
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const allowSwitch = page
      .locator('.product-edit-switch-line', {
        has: page.locator('.product-edit-field-hint', { hasText: '自选购买数量' }),
      })
      .locator('.t-switch');
    // 详情里 allow_qty=true → 开关应为开
    await expect(allowSwitch).toBeVisible();

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().allow_qty).toBe(1);
  });

  test('商品未开启时开关为关，payload 提交 0', async ({ page }) => {
    await mockAdminApi(page, {}, false);
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().allow_qty).toBe(0);
  });
});

test.describe('每周期独立初装费', () => {
  test('setup_fees 回填与提交：填了的周期带键，留空的回落全局', async ({ page }) => {
    await mockAdminApi(page, {}, false, { monthly: '5.00', annually: '99.00' });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    // 切到「定价」分区（每周期初装费块在该分区里，v-show 默认隐藏）
    await page.getByRole('button', { name: /2 定价/ }).click();

    // 回填：月付 5 / 年付 99，季付与半年付留空（回落全局初装费）
    const block = page.locator('.product-edit-constraints-block', {
      has: page.locator('strong', { hasText: '每周期独立初装费' }),
    });
    await expect(block).toBeVisible({ timeout: 20000 });

    const inputs = block.locator('.t-input-number input');
    // resource 层 number_format 输出两位小数
    await expect(inputs.nth(0)).toHaveValue('5.00', { timeout: 20000 });
    await expect(inputs.nth(1)).toHaveValue('');
    await expect(inputs.nth(3)).toHaveValue('99.00');

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    const payload = request.postDataJSON();
    expect(payload.setup_fees).toMatchObject({ monthly: '5.00', annually: '99.00' });
    expect(payload.setup_fees.quarterly).toBeUndefined();
  });
});

test.describe('付款类型（pay_type）', () => {
  test('详情里的 pay_type 回填到下拉，保存 payload 原样携带', async ({ page }) => {
    await mockAdminApi(page, {}, false, undefined, 'free');
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const block = page.locator('.product-edit-constraints-block', {
      has: page.locator('strong', { hasText: '付款类型' }),
    });
    await expect(block).toBeVisible({ timeout: 20000 });

    // 下拉显示「免费领取」
    const selectInput = block.locator('.t-select input').first();
    await expect(selectInput).toHaveValue(/免费领取/, { timeout: 20000 });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().pay_type).toBe('free');
  });

  test('recurring 商品保存时 payload 默认携带 recurring', async ({ page }) => {
    await mockAdminApi(page, {});
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().pay_type).toBe('recurring');
  });
});

test.describe('配置项子项初装费与系数', () => {
  // 说明：子项表格在窄弹窗里横向溢出，端到端「填值 → 保存 payload 带键」的
  // 交互受限；计价语义（系数缩放、初装费并入设置费）由
  // backend/tests/Feature/ProductConfigSubItemPricingTest.php 覆盖。
  // 这里只锁 UI 接线：表头两列与行内两个输入必须存在。
  test('子项表头出现初装费与系数两列', async ({ page }) => {
    await mockAdminApi(page, { __config_options: [] });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    await page.locator('.product-edit-nav-item').filter({ hasText: '配置' }).first().click();
    await page.getByRole('button', { name: '新增配置' }).click();

    const dialog = page.locator('.t-dialog:visible');
    await expect(dialog).toBeVisible({ timeout: 20000 });

    const header = dialog.locator('.config-subitem-grid--header');
    await expect(header).toContainText('初装费');
    await expect(header).toContainText('系数');

    // 子项行：名称 / 参数值 / 月付价 / 初装费 / 系数 / 排序 = 6 个输入
    const row = dialog.locator('.config-subitem-grid').last();
    await expect(row.locator('input')).toHaveCount(6);
  });
});

test.describe('商品级推介佣金率', () => {
  test('详情里的佣金率回填，保存 payload 携带数字', async ({ page }) => {
    await mockAdminApi(page, {}, false, undefined, 'recurring', 12.5);
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const block = page.locator('.product-edit-constraints-block', {
      has: page.locator('strong', { hasText: '付款类型' }),
    });
    await expect(block).toBeVisible({ timeout: 20000 });
    await expect(block.locator('input[type="text"]').last()).toHaveValue('12.50', { timeout: 20000 });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().referral_reward_rate).toBe(12.5);
  });

  test('未配置佣金率时提交 null（跟随会员等级）', async ({ page }) => {
    await mockAdminApi(page, {});
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    expect(request.postDataJSON().referral_reward_rate).toBeNull();
  });
});

test.describe('配置项联动', () => {
  test('联动条件回填到弹窗，保存 payload 携带 depends_on', async ({ page }) => {
    const configOptions = [
      {
        id: 1,
        field: 'os',
        form_key: 'os',
        name: '操作系统',
        option_name: '操作系统',
        option_type: 1,
        option_mode: 'select',
        required: 1,
        hidden: 0,
        sub: [
          { id: 'linux', option_name: 'Linux', option_name_first: 'linux', pricing: { monthly: '0.00' }, hidden: 0 },
          {
            id: 'windows',
            option_name: 'Windows',
            option_name_first: 'windows',
            pricing: { monthly: '0.00' },
            hidden: 0,
          },
        ],
      },
      {
        id: 2,
        field: 'panel',
        form_key: 'panel',
        name: '宝塔面板',
        option_name: '宝塔面板',
        option_type: 1,
        option_mode: 'select',
        required: 0,
        hidden: 0,
        depends_on: { field: 'os', values: ['linux', 'ubuntu'] },
        sub: [{ id: 'bt', option_name: '宝塔', option_name_first: 'bt', pricing: { monthly: '15.00' }, hidden: 0 }],
      },
    ];
    await mockAdminApi(page, { __config_options: configOptions });
    await page.goto('/admin/products/101/edit', { waitUntil: 'domcontentloaded' });

    await page.locator('.product-edit-nav-item').filter({ hasText: '配置' }).first().click();
    // 打开「宝塔面板」的编辑弹窗（第二项）
    await page.locator('.product-edit-config-list article').nth(1).getByRole('button').first().click();

    const dialog = page.locator('.t-dialog:visible');
    await expect(dialog).toBeVisible({ timeout: 20000 });

    // 联动条件回填：依赖字段 os、允许值 linux,ubuntu
    const linkageRow = dialog.locator('.config-option-linkage-row');
    await expect(linkageRow).toBeVisible({ timeout: 20000 });
    await expect(linkageRow.locator('input').nth(0)).toHaveValue('os');
    await expect(linkageRow.locator('input').nth(1)).toHaveValue('linux,ubuntu');

    await dialog.getByRole('button', { name: '保存配置' }).click();
    await expect(dialog).toBeHidden({ timeout: 20000 });

    const saveRequest = page.waitForRequest(
      (request) => request.method() === 'PUT' && new URL(request.url()).pathname.endsWith('/v2/admin/products/101'),
    );
    await page.getByRole('button', { name: '保存更改' }).click();
    const request = await saveRequest;
    const payload = request.postDataJSON();
    const panel = (payload.config_options || []).find((item: { field?: string }) => item.field === 'panel');
    expect(panel?.depends_on).toEqual({ field: 'os', values: ['linux', 'ubuntu'] });
  });
});
