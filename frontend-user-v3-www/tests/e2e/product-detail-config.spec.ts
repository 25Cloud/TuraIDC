import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 独立配置页（/products/:id）的选配、报价与展示回归。
 *
 * 本文件锚定四类历史问题：
 *
 * 1. 地区选择失效：上游给地区字段起的 key 各不相同（region / area / node…）。
 *    页面曾按 configForm.region 读写、报价也直接读 region，用户点了「香港」
 *    报价与提交仍是默认地区。现在读写统一走共享层的 regionValue（regionFieldKey），
 *    提交给上游的是选项的传参值（value），不是数字 id。
 * 2. 整页闪烁：切换系统版本 / 计费周期会触发整页 v-loading 遮罩，看起来像整页重刷。
 *    现在遮罩只在「首次还没有商品数据」时出现。
 * 3. 代理折扣不展示：命中代理折扣矩阵时报价里 total 已是折后价，但明细没有折扣行，
 *    用户看到的各项之和与合计对不上。现在补原价划线、折扣标签与折扣行。
 * 4. 独立配置页缺少机型对比：同组其它机型只活在一排 tab 里。现在桌面端给对比表，
 *    移动端给抽屉式选择器。
 */

const PRODUCT_ID = 2001;
const SIBLING_PRODUCT_ID = 2002;
const SECOND_GROUP_ID = 112;
const THIRD_GROUP_ID = 1030;

// 地区字段故意用 area：真实上游就是这么给的，写死 region 会导致选中值读不到
const AREA_CONFIG = {
  id: 900001,
  field: "area",
  spec_key: "",
  form_key: "area",
  submit_field: "area",
  name: "地区",
  description: "",
  hidden: 0,
  required: 0,
  sort_order: 1,
  option_type: 6,
  option_mode: "select",
  parameter: "美国|us,香港|hk",
  qty_minimum: 0,
  qty_maximum: 0,
  qty_step: 1,
  qty_stage: 1,
  unit: "",
  suffix_text: "",
  text_content: "",
  sub: [
    {
      id: 9001,
      label: "",
      version: "美国",
      option_name: "美国",
      value: "us",
      option_name_first: "美国",
      hidden: 0,
      sort_order: 0,
      qty_minimum: 0,
      qty_maximum: 0,
    },
    {
      id: 9002,
      label: "",
      version: "香港",
      option_name: "香港",
      value: "hk",
      option_name_first: "香港",
      hidden: 0,
      sort_order: 1,
      qty_minimum: 0,
      qty_maximum: 0,
    },
  ],
};

// 同一个系统两个版本：切版本是「整页闪烁」用例的触发点
const OS_CONFIG = {
  id: 900002,
  field: "os",
  spec_key: "",
  form_key: "os",
  submit_field: "os",
  name: "操作系统",
  description: "",
  hidden: 0,
  required: 0,
  sort_order: 2,
  option_type: 6,
  option_mode: "select",
  parameter: "CentOS^7.9|centos79,CentOS^8.5|centos85",
  qty_minimum: 0,
  qty_maximum: 0,
  qty_step: 1,
  qty_stage: 1,
  unit: "",
  suffix_text: "",
  text_content: "",
  sub: [
    {
      id: 8101,
      label: "",
      version: "CentOS^7.9",
      option_name: "CentOS^7.9",
      value: "centos79",
      option_name_first: "CentOS^7.9",
      hidden: 0,
      sort_order: 0,
      qty_minimum: 0,
      qty_maximum: 0,
    },
    {
      id: 8102,
      label: "",
      version: "CentOS^8.5",
      option_name: "CentOS^8.5",
      value: "centos85",
      option_name_first: "CentOS^8.5",
      hidden: 0,
      sort_order: 1,
      qty_minimum: 0,
      qty_maximum: 0,
    },
  ],
};

// 弹性数量型配置项（虚拟主机「每月流量」同款）：unit 由后端按魔方默认单位
// （option_type 9 → GB）兜底下发，前端只负责渲染，不再各自硬编码单位
const QUOTA_CONFIG = {
  id: 900003,
  field: "quotaflow",
  spec_key: "",
  form_key: "quotaflow",
  submit_field: "quotaflow",
  name: "每月流量",
  description: "",
  hidden: 0,
  required: 0,
  sort_order: 3,
  option_type: 9,
  option_mode: "range",
  parameter: "",
  qty_minimum: 10,
  qty_maximum: 500,
  qty_step: 1,
  qty_stage: 1,
  unit: "GB",
  suffix_text: "",
  text_content: "",
  sub: [],
};
const PRICING_ENTRIES = [
  {
    cycle: "monthly",
    label: "月付",
    amount: "100.00",
    setup_fee: "0.00",
    total_amount: "100.00",
  },
  {
    cycle: "quarterly",
    label: "季付",
    amount: "280.00",
    setup_fee: "0.00",
    total_amount: "280.00",
  },
];

function detailProduct(
  id: number,
  name: string,
  extraConfigs: unknown[] = [],
  descriptionHtml = "<p>测试机型网络与规格说明。</p>",
) {
  return {
    id,
    name,
    display_name: name,
    product_display_name: name,
    combined_display_name: name,
    instance_spec_text: name,
    product_type: "cloud_server",
    type: "cloud_server",
    type_label: "云服务器",
    first_product_group_id: 3,
    first_product_group_code: "cloud_server",
    first_product_group_slug: "cloud-server",
    first_product_group_name: "云服务器",
    second_product_group_id: SECOND_GROUP_ID,
    second_product_group_name: "香港",
    third_product_group_id: THIRD_GROUP_ID,
    third_product_group_name: "计算型",
    effective_product_group_id: THIRD_GROUP_ID,
    effective_product_group_level: 3,
    group_level_label: "三级分组",
    group_path_text: "云服务器 / 香港 / 计算型",
    service_type_code: "cloud_server",
    pricing: { monthly: "100.00", quarterly: "280.00" },
    pricing_entries: PRICING_ENTRIES,
    primary_cycle: "monthly",
    primary_price: "100.00",
    setup_fee: "0.00",
    setup_fee_display: "0.00",
    stock: -1,
    auto_setup: 1,
    spec_highlights: [],
    spec_highlight_text: "",
    description_html: descriptionHtml,
    config_options: [AREA_CONFIG, OS_CONFIG, ...extraConfigs],
    group: {
      id: THIRD_GROUP_ID,
      name: "计算型",
      display_name: name,
      slogan: "",
      parent_id: SECOND_GROUP_ID,
      parent_name: "香港",
      parent_slogan: "",
      effective_product_group_id: THIRD_GROUP_ID,
      effective_product_group_level: 3,
      full_name: "云服务器 / 香港 / 计算型",
    },
    // 未登录 / 未命中折扣矩阵时的商品级折扣字段
    has_agent_discount: false,
    agent_group_name: "",
    agent_discount_percent: "",
    agent_primary_price: "0.00",
  };
}

// 机型对比表的数据源：同组在售商品，字段与列表式机型表一致
function groupProduct(id: number, name: string, extra: Record<string, unknown> = {}) {
  return {
    id,
    name,
    display_name: name,
    product_display_name: name,
    combined_display_name: name,
    instance_spec_text: name,
    first_product_group_id: 3,
    first_product_group_code: "cloud_server",
    first_product_group_slug: "cloud-server",
    second_product_group_id: SECOND_GROUP_ID,
    second_product_group_name: "香港",
    third_product_group_id: THIRD_GROUP_ID,
    third_product_group_name: "计算型",
    cpu_display: "4 vCPU",
    memory_display: "8G",
    cpu_model_name: "Intel Xeon Platinum 8369B",
    cpu_base_frequency: "2.7",
    cpu_turbo_frequency: "3.5",
    primary_cycle: "monthly",
    primary_price: "100.00",
    pricing: { monthly: "100.00" },
    pricing_entries: [PRICING_ENTRIES[0]],
    setup_fee: "0.00",
    stock: -1,
    auto_setup: 1,
    spec_highlights: [],
    has_agent_discount: false,
    agent_discount_percent: "",
    agent_primary_price: "0.00",
    ...extra,
  };
}

const GROUP_PRODUCTS = [
  groupProduct(PRODUCT_ID, "计算型 S1"),
  groupProduct(SIBLING_PRODUCT_ID, "计算型 S2", {
    cpu_display: "8 vCPU",
    memory_display: "16G",
    cpu_model_name: "AMD EPYC 7K62",
    primary_price: "220.00",
    pricing: { monthly: "220.00" },
    pricing_entries: [
      {
        cycle: "monthly",
        label: "月付",
        amount: "220.00",
        setup_fee: "0.00",
        total_amount: "220.00",
      },
    ],
  }),
];

type QuoteOptions = {
  agentDiscount?: boolean;
};

function buildQuote(options: QuoteOptions = {}) {
  if (options.agentDiscount) {
    return {
      base_amount: "100.00",
      config_amount: "0.00",
      setup_fee: "0.00",
      subtotal_amount: "85.00",
      discount_amount: "0.00",
      total_amount: "85.00",
      original_total_amount: "100.00",
      agent_discount_rate: "85.00",
      agent_discount_amount: "15.00",
      agent_amount: "85.00",
      agent_group_name: "金牌代理",
      agent_discount_percent: "8.5折",
      user_coupon_id: 0,
      coupon: null,
      available_coupons: [],
      quote_token: "quote-token-agent",
      items: [],
    };
  }

  return {
    base_amount: "100.00",
    config_amount: "0.00",
    setup_fee: "0.00",
    subtotal_amount: "100.00",
    discount_amount: "0.00",
    total_amount: "100.00",
    original_total_amount: "100.00",
    agent_discount_rate: "100.00",
    agent_discount_amount: "0.00",
    agent_amount: "100.00",
    agent_group_name: "",
    agent_discount_percent: "",
    user_coupon_id: 0,
    coupon: null,
    available_coupons: [],
    quote_token: "quote-token",
    items: [],
  };
}

async function mockSiteApi(
  page: Page,
  options: {
    quote?: QuoteOptions;
    siteConfig?: Record<string, unknown>;
    rangeConfig?: boolean;
    /** 商品描述富文本：正文清单符号的回归用例需要一条 <ul> */
    descriptionHtml?: string;
  } = {},
) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "操作成功", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({
        site_name: "测试站点",
        // 本文件锚定卡片式独立配置页的渲染；同一地址在列表式下由选购页内联配置
        product_display_mode: "card",
        ...(options.siteConfig || {}),
      });
    }

    // 机型对比表的数据源
    if (pathname.startsWith("/v2/site/product-groups/")) {
      return respond({ list: GROUP_PRODUCTS, total: GROUP_PRODUCTS.length });
    }

    const stockMatch = pathname.match(/^\/v2\/site\/products\/(\d+)\/stock$/);
    if (stockMatch) {
      return respond({ stock: -1 });
    }

    if (pathname.match(/^\/v2\/site\/products\/(\d+)\/quote$/)) {
      return respond(buildQuote(options.quote));
    }

    const detailMatch = pathname.match(/^\/v2\/site\/products\/(\d+)$/);
    if (detailMatch) {
      const id = Number(detailMatch[1]);
      const product =
        id === SIBLING_PRODUCT_ID
          ? detailProduct(SIBLING_PRODUCT_ID, "计算型 S2", options.rangeConfig ? [QUOTA_CONFIG] : [])
          : detailProduct(
              PRODUCT_ID,
              "计算型 S1",
              options.rangeConfig ? [QUOTA_CONFIG] : [],
              options.descriptionHtml,
            );

      return respond({ product });
    }

    if (pathname === "/v2/site/notices" || pathname === "/v2/site/help-articles") {
      return respond({ list: [] });
    }

    return respond({ list: [], total: 0 });
  });
}

// 统一路由后的商品地址：/products/{typeSlug}/{二级}/{三级}/{商品}
const detailPath = `/products/cloud-server/${SECOND_GROUP_ID}/${THIRD_GROUP_ID}/${PRODUCT_ID}`;
const siblingDetailPath = `/products/cloud-server/${SECOND_GROUP_ID}/${THIRD_GROUP_ID}/${SIBLING_PRODUCT_ID}`;

function regionGroup(page: Page) {
  // 分组标题走 i18n，中文为「区域」，用正则同时兼容「地区」
  return page
    .locator(".cfg-group")
    .filter({ hasText: /区域|地区/ })
    .first();
}

test.describe("独立配置页选配与报价", () => {
  test("弹性数量配置：输入框、摘要与移动端滑块都带单位", async ({ page }) => {
      // 窄屏项目无桌面数量输入框；移动端滑块断言在本用例内通过视口缩放覆盖
      test.skip(test.info().project.name === "mobile", "移动端滑块单位由桌面项目的窄视口段覆盖");
    const shot = (name: string) =>
      `${process.env.TEMP || "."}\\turaidc-shot-${name}.png`;

    await mockSiteApi(page, { rangeConfig: true });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    // 桌面：数量输入框右侧带单位（unit 由后端下发，前端只渲染）
    const numberUnit = page.locator(".number-input-unit .number-unit");
    await expect(numberUnit).toHaveText("GB");

    // 配置摘要：数量值拼上单位（此前是裸数字「10」）
    const summaryRow = page.locator(".cost-detail .cost-item", { hasText: "每月流量" });
    await expect(summaryRow).toContainText("10GB");

    await page.screenshot({ path: shot("unit-desktop"), fullPage: true });

    // 移动端：滑块步进器数值旁同样带单位
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator(".pd-body")).toBeVisible();
    const stepperUnit = page.locator(".mrange-unit").first();
    await expect(stepperUnit).toHaveText("GB");
    await page.screenshot({ path: shot("unit-mobile"), fullPage: true });
  });

  test("切换地区后报价带的是所选地区的传参值", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page);
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    // 首屏报价也走同一个接口，所以按「请求体里地区已经是 hk」来等，
    // 不能只等第一个 quote 请求（那可能是加载时那个默认地区的报价）。
    const quoteWithSelectedRegion = page.waitForRequest(
      (request) => {
        if (request.method() !== "POST" || !request.url().includes("/quote")) {
          return false;
        }

        const payload = request.postDataJSON() as {
          config?: Record<string, unknown>;
        };

        return payload?.config?.area === "hk";
      },
      { timeout: 10_000 },
    );

    await regionGroup(page).locator(".opt-btn", { hasText: "香港" }).click();

    const body = (await quoteWithSelectedRegion).postDataJSON() as {
      config?: Record<string, unknown>;
    };

    // 传参值而不是数字 id：上游只认 value
    expect(body.config?.area).toBe("hk");
  });

  test("切换系统版本与计费周期不出现整页 loading 遮罩", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page);
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    const bodyHandle = await page.locator(".pd-body").elementHandle();
    expect(bodyHandle).not.toBeNull();

    await page.locator(".ver-btn").nth(1).click();
    await expect(page.locator(".el-loading-mask")).toHaveCount(0);
    await expect(page.locator(".pd-body")).toBeVisible();

    await page.locator(".cycle-btn").nth(1).click();
    await expect(page.locator(".el-loading-mask")).toHaveCount(0);
    await expect(page.locator(".pd-body")).toBeVisible();

    // 元素没有被卸载重建：整页闪烁的实质就是配置区整个被替换掉
    expect(await bodyHandle?.evaluate((el) => el.isConnected)).toBe(true);
  });

  test("命中代理折扣时展示原价、折扣标签与折扣行", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page, { quote: { agentDiscount: true } });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    const discountRow = page
      .locator(".cost-item--discount")
      .filter({ hasText: "代理折扣" })
      .first();
    await expect(discountRow).toBeVisible();
    await expect(discountRow).toContainText("金牌代理");
    await expect(discountRow).toContainText("-¥15.00");

    // 合计区（统一结算栏）：原价划线 + 折后应付 + 折扣标签
    await expect(page.locator(".checkout-bar-original")).toContainText("100.00");
    await expect(page.locator(".checkout-bar-price")).toContainText("85.00");
    await expect(page.locator(".checkout-bar-discount-tag")).toContainText(
      "8.5折",
    );
  });

  test("机型对比表列出同组机型，点击切换后仍停在本页", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page);
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    const table = page.locator(".pd-sku");
    await expect(table).toBeVisible();
    await expect(table.locator(".sku-row--head")).toContainText("实例规格");
    await expect(table.locator("button.sku-row")).toHaveCount(
      GROUP_PRODUCTS.length,
    );

    await table.locator("button.sku-row").nth(1).click();

    await expect(page).toHaveURL(new RegExp(`${siblingDetailPath}$`));
    await expect(page.locator(".pd-body")).toBeVisible();
  });

  test("顶部只保留返回按钮，不再重复机型 tab 与产品名下栏", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page);
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    // 返回入口：此前这里是「分类」，点它只会把用户丢回列表
    await expect(page.locator(".pd-topbar .back-btn")).toBeVisible();
    await expect(page.locator(".pd-topbar .category-btn")).toHaveCount(0);

    // 机型切换只保留机型对比表这一处；顶部重复的 tab 与产品名下栏已删除
    await expect(page.locator(".sib-tab")).toHaveCount(0);
    await expect(page.locator(".pd-name-bar")).toHaveCount(0);
    await expect(page.locator(".pd-sku")).toBeVisible();
  });

  test("后台关闭机型对比后不再渲染对比表", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page, {
      siteConfig: { product_detail_spec_compare: "0" },
    });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    await expect(page.locator(".pd-sku")).toHaveCount(0);
  });

  test("后台把版心配成铺满时独立配置页跟随铺满", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page, {
      siteConfig: { product_page_layout: "full" },
    });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    await expect(page.locator(".pd-page")).toHaveClass(/pd-page--full/);
  });

  test("后台配置的版心最大宽度生效", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page, {
      siteConfig: {
        product_page_layout: "contained",
        product_page_max_width: "1400",
      },
    });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    await expect(page.locator(".pd-page")).not.toHaveClass(/pd-page--full/);
    // 最大宽度以 CSS 变量下发，样式里统一按它限宽
    await expect(page.locator(".pd-page")).toHaveAttribute(
      "style",
      /--pd-content-max:\s*1400px/,
    );
  });
});

test.describe("独立配置页移动端抽屉选择器", () => {
  test.use({ viewport: { width: 390, height: 844 } });

  test("地区与机型在移动端走抽屉选择，桌面表格不渲染", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    await mockSiteApi(page);
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();

    // 桌面端机型对比表在移动端不渲染
    await expect(page.locator(".pd-sku")).toHaveCount(0);

    // 地区：触发器 → 抽屉 → 选中 → 回填
    const region = regionGroup(page);
    await region.locator(".mobile-picker-trigger").click();
    await page.locator(".mopt-item", { hasText: "香港" }).click();
    await page.locator(".ms-action--primary").click();
    await expect(region.locator(".mobile-picker-trigger")).toContainText("香港");

    // 机型：同组两个机型都出现在抽屉里
    const skuGroup = page
      .locator(".cfg-group")
      .filter({ hasText: "商品规格" })
      .first();
    await skuGroup.locator(".mobile-picker-trigger").click();
    await expect(page.locator(".mopt-item")).toHaveCount(GROUP_PRODUCTS.length);
    await expect(page.locator(".mopt-item", { hasText: "计算型 S2" })).toBeVisible();
  });

  test("商品描述里的清单保留圆点：站点级 reset 不能把它清成无符号散行", async ({ page }) => {
    // 上游回填的描述就是这种形态（928 个在售商品里 596 个是 <ul><li>）
    await mockSiteApi(page, {
      descriptionHtml: [
        "<ul>",
        "<li>大陆方向：香港CFMT清洗</li>",
        "<li>海外方向：10+国家</li>",
        "<li>节点数量：100+</li>",
        "</ul>",
      ].join("\n"),
    });
    await page.goto(detailPath);

    const body = page.locator(".pd-desc-body");
    await expect(body).toBeVisible();
    await expect(body).toContainText("大陆方向：香港CFMT清洗");

    const list = body.locator("ul");
    await expect(list.locator("li")).toHaveCount(3);

    // 站点级 global.scss 给 ul/ol 设了 list-style: none；描述块必须按语义补回符号
    expect(await list.evaluate((el) => getComputedStyle(el).listStyleType)).toBe("disc");
    expect(
      await list
        .locator("li")
        .first()
        .evaluate((el) => getComputedStyle(el).listStyleType),
    ).toBe("disc");

    const indent = await list.evaluate(
      (el) => Number.parseFloat(getComputedStyle(el).paddingLeft) || 0,
    );
    expect(indent).toBeGreaterThan(10);
  });

  /**
   * 费用明细：桌面端在右侧栏，手机端侧栏被隐藏，入口放进底部结算栏。
   * 两处必须是同一份行结构（商品 + 各配置项 + 总价），与列表式的明细表同款。
   */
  test("卡片式配置页的费用明细：桌面在侧栏，手机在底栏抽屉", async ({ page }) => {
    await mockSiteApi(page);

    // 桌面：右侧栏有费用明细块
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(detailPath);
    await expect(page.locator(".pd-aside .cost-breakdown")).toBeVisible();
    await expect(page.locator(".pd-aside .cost-breakdown")).toContainText(
      "基础价格",
    );

    // 手机：侧栏隐藏，底栏出现「费用明细」入口，点开是同一张明细表
    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await expect(page.locator(".pd-aside")).toBeHidden();

    // 统一结算栏的入口区（与选购页同一份组件）
    const costEntry = page.locator(".checkout-bar-link").filter({ hasText: "费用明细" });
    await expect(costEntry).toBeVisible();
    await costEntry.click();

    const sheet = page.locator(".ms-drawer");
    await expect(sheet).toBeVisible();
    await expect(sheet.locator(".cost-table-row").first()).toContainText("商品");
    // 商品行 + 至少一条配置项行
    await expect
      .poll(async () => sheet.locator(".cost-table-row").count())
      .toBeGreaterThan(1);
    await expect(sheet).toContainText("总价");
  });
});

test.describe("独立配置页视觉快照", () => {
  test("桌面 / 平板 / 手机三档截图落临时目录供人工比对", async ({ page }) => {
      test.skip(test.info().project.name === "mobile", "断言桌面列表式配置布局，窄屏形态不同，由窄视口巡检覆盖");
    const shot = (name: string) =>
      `${process.env.TEMP || "."}\\turaidc-pd-${name}.png`;

    await mockSiteApi(page, { quote: { agentDiscount: true } });

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(detailPath);
    await expect(page.locator(".pd-body")).toBeVisible();
    await page.screenshot({ path: shot("desktop"), fullPage: true });

    await page.setViewportSize({ width: 820, height: 1180 });
    await page.reload();
    await expect(page.locator(".pd-body")).toBeVisible();
    await page.screenshot({ path: shot("tablet"), fullPage: true });

    await page.setViewportSize({ width: 390, height: 844 });
    await page.reload();
    await expect(page.locator(".pd-body")).toBeVisible();
    await page.screenshot({ path: shot("mobile"), fullPage: true });
  });
});
