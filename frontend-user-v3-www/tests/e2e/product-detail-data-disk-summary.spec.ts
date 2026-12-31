import type { Page, Route } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 独立配置页当前配置摘要：0G/负数数据盘不展示，正值数据盘正常展示，普通配置的 0 值不变。
 * 摘要过滤口径与报价 payload 只提交正值数据盘保持一致。
 */
const PRODUCT_ID = 2001;
const SECOND_GROUP_ID = 112;
const THIRD_GROUP_ID = 1030;
const DETAIL_PATH = `/products/cloud-server/${SECOND_GROUP_ID}/${THIRD_GROUP_ID}/${PRODUCT_ID}`;

function numberConfig(overrides: Record<string, unknown>) {
  return {
    id: 0,
    field: "",
    spec_key: "",
    form_key: "",
    submit_field: "",
    name: "",
    description: "",
    hidden: 0,
    required: 0,
    sort_order: 0,
    option_type: 9,
    option_mode: "range",
    parameter: "",
    qty_minimum: 0,
    qty_maximum: 2000,
    qty_step: 1,
    qty_stage: 1,
    unit: "G",
    suffix_text: "",
    text_content: "",
    sub: [],
    ...overrides,
  };
}

function detailProduct() {
  const name = "计算型 S1";
  return {
    id: PRODUCT_ID,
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
    pricing: { monthly: "100.00" },
    pricing_entries: [
      {
        cycle: "monthly",
        label: "月付",
        amount: "100.00",
        setup_fee: "0.00",
        total_amount: "100.00",
      },
    ],
    primary_cycle: "monthly",
    primary_price: "100.00",
    setup_fee: "0.00",
    setup_fee_display: "0.00",
    stock: -1,
    auto_setup: 1,
    spec_highlights: [],
    spec_highlight_text: "",
    description_html: "<p>测试机型网络与规格说明。</p>",
    config_options: [
      numberConfig({
        id: 900001,
        field: "system_disk_size",
        form_key: "system_disk_size",
        name: "系统盘",
        sort_order: 1,
        qty_minimum: 20,
        qty_maximum: 200,
        unit: "G",
      }),
      numberConfig({
        id: 900002,
        field: "data_disk_size",
        form_key: "data_disk_size",
        name: "数据盘",
        sort_order: 2,
        qty_minimum: 0,
        qty_maximum: 2000,
        unit: "G",
        default_value: "0",
      }),
      numberConfig({
        id: 900003,
        field: "data_disk_size_2",
        form_key: "data_disk_size_2",
        name: "数据盘 2",
        sort_order: 3,
        qty_minimum: 0,
        qty_maximum: 2000,
        unit: "GB",
        default_value: "0",
      }),
      numberConfig({
        id: 900004,
        field: "custom_quota",
        form_key: "custom_quota",
        name: "自定义配额",
        sort_order: 4,
        qty_minimum: 0,
        qty_maximum: 100,
        unit: "GB",
      }),
    ],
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
    has_agent_discount: false,
    agent_group_name: "",
    agent_discount_percent: "",
    agent_primary_price: "0.00",
  };
}

async function mockSiteApi(page: Page) {
  await page.route("**/api/v2/site/**", async (route: Route) => {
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
        product_display_mode: "card",
      });
    }

    if (pathname.startsWith("/v2/site/product-groups/")) {
      return respond({ list: [detailProduct()], total: 1 });
    }

    if (/^\/v2\/site\/products\/\d+\/stock$/.test(pathname)) {
      return respond({ stock: -1 });
    }

    if (/^\/v2\/site\/products\/\d+\/quote$/.test(pathname)) {
      return respond({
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
      });
    }

    if (/^\/v2\/site\/products\/\d+$/.test(pathname)) {
      return respond({ product: detailProduct() });
    }

    if (pathname === "/v2/site/notices" || pathname === "/v2/site/help-articles") {
      return respond({ list: [] });
    }

    return respond({ list: [], total: 0 });
  });
}

test.describe("独立配置页数据盘摘要", () => {
  test("0G 数据盘不展示，调整为正数后展示，再次归零后隐藏", async ({ page }) => {
    await mockSiteApi(page);
    await page.goto(DETAIL_PATH);
    await expect(page.locator(".pd-body")).toBeVisible();

    const summary = page.locator(".cost-detail");
    const rowByLabel = (label: string) =>
      summary.locator(".cost-item").filter({
        has: page.locator("span", { hasText: new RegExp(`^${label}$`) }),
      });
    const dataDiskRow = rowByLabel("数据盘");
    const secondDataDiskRow = rowByLabel("数据盘 2");
    const customQuotaRow = rowByLabel("自定义配额");

    // 初始默认 0G：两块数据盘都不进入摘要；普通数值配置的 0 值照常展示
    await expect(rowByLabel("系统盘")).toContainText("20G");
    await expect(customQuotaRow).toContainText("0GB");
    await expect(dataDiskRow).toHaveCount(0);
    await expect(secondDataDiskRow).toHaveCount(0);

    // 移动端区间项是 MobileRangePicker（range slider），桌面端是 el-input-number。
    // 两种视口都通过真实控件的 input 事件改值，确保 v-model 与报价刷新链路被覆盖。
    const isMobileRange = (await page.locator(".mrange").count()) > 0;
    const setNumberValue = async (label: string, value: number) => {
      if (isMobileRange) {
        const slider = page
          .locator(".mrange")
          .filter({
            has: page.locator(".mrange-label", {
              hasText: new RegExp(`^${label}$`),
            }),
          })
          .locator('input[type="range"]');
        await slider.evaluate((el, next) => {
          const input = el as HTMLInputElement;
          input.value = String(next);
          input.dispatchEvent(new Event("input", { bubbles: true }));
        }, value);
        return;
      }

      const input = page
        .locator(".spec-row")
        .filter({
          has: page.locator(".spec-label", {
            hasText: new RegExp(`^${label}$`),
          }),
        })
        .locator("input");
      await input.fill(String(value));
      await input.press("Tab");
    };

    // 调整数据盘容量为正数：立即进入摘要
    await setNumberValue("数据盘", 20);
    await expect(dataDiskRow).toHaveCount(1);
    await expect(dataDiskRow).toContainText("20G");

    // 第二块数据盘（带序号后缀）同样只在正值时展示
    await setNumberValue("数据盘 2", 30);
    await expect(secondDataDiskRow).toHaveCount(1);
    await expect(secondDataDiskRow).toContainText("30GB");

    // 归零后立即从摘要移除，普通配置不变
    await setNumberValue("数据盘", 0);
    await setNumberValue("数据盘 2", 0);
    await expect(dataDiskRow).toHaveCount(0);
    await expect(secondDataDiskRow).toHaveCount(0);
    await expect(customQuotaRow).toContainText("0GB");
    await expect(rowByLabel("系统盘")).toContainText("20G");
  });
});
