import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 接口错误态回归（首页主体接口、商品报价接口）。
 *
 * 走查发现两处「静默失败」：接口挂了页面既不提示也不给重试入口——
 *
 * 1. 首页 `/v2/site/home` 失败时 `homeLoadSucceeded` 停在 false，模板一直渲染
 *    骨架：用户看到的是永久灰色占位，无法判断是加载慢还是坏了。
 * 2. 商品报价 `/v2/site/products/{id}/quote` 失败时静默清空报价，费用面板退回
 *    基础价格、结算按钮置灰，用户看不出是「算不出来」还是「价格就是这个」。
 *
 * 两处现在都必须给出可见错误文案与「重新加载 / 重试」入口，且重试成功后恢复正常。
 */

const PRODUCT_ID = 2001;
const SECOND_GROUP_ID = 112;
const THIRD_GROUP_ID = 1030;
const detailPath = `/products/cloud-server/${SECOND_GROUP_ID}/${THIRD_GROUP_ID}/${PRODUCT_ID}`;

type Switch = { fail: boolean };

const PRICING_ENTRIES = [
  { cycle: "monthly", label: "月付", amount: "100.00", setup_fee: "0.00", total_amount: "100.00" },
];

function detailProduct() {
  return {
    id: PRODUCT_ID,
    name: "计算型 S1",
    display_name: "计算型 S1",
    combined_display_name: "计算型 S1",
    instance_spec_text: "2 vCPU / 2 GiB",
    product_type: "cloud_server",
    type: "cloud_server",
    first_product_group_id: 3,
    first_product_group_code: "cloud_server",
    first_product_group_slug: "cloud-server",
    first_product_group_name: "云服务器",
    second_product_group_id: SECOND_GROUP_ID,
    second_product_group_name: "香港",
    third_product_group_id: THIRD_GROUP_ID,
    third_product_group_name: "计算型",
    effective_product_group_id: THIRD_GROUP_ID,
    group_path_text: "云服务器 / 香港 / 计算型",
    pricing: { monthly: "100.00" },
    pricing_entries: PRICING_ENTRIES,
    primary_cycle: "monthly",
    primary_price: "100.00",
    setup_fee: "0.00",
    stock: -1,
    auto_setup: 1,
    spec_highlights: [],
    description_html: "<p>测试机型说明。</p>",
    config_options: [],
    group: {
      id: THIRD_GROUP_ID,
      name: "计算型",
      display_name: "计算型",
      parent_id: SECOND_GROUP_ID,
      parent_name: "香港",
      effective_product_group_id: THIRD_GROUP_ID,
      full_name: "云服务器 / 香港 / 计算型",
    },
    has_agent_discount: false,
    agent_primary_price: "0.00",
  };
}

function buildQuote() {
  return {
    base_amount: "100.00",
    config_amount: "0.00",
    setup_fee: "0.00",
    subtotal_amount: "100.00",
    discount_amount: "0.00",
    total_amount: "100.00",
    original_total_amount: "100.00",
    agent_amount: "100.00",
    agent_discount_amount: "0.00",
    agent_discount_rate: "100.00",
    user_coupon_id: 0,
    coupon: null,
    available_coupons: [],
    quote_token: "quote-token",
    items: [],
  };
}

const FAIL_BODY = JSON.stringify({ code: 50000, message: "服务暂时不可用" });

/** 首页主体接口：失败 → 成功后返回最小可用数据 */
async function mockHomeApi(page: Page, state: Switch) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "操作成功", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({ site_name: "测试站点" });
    }

    if (pathname === "/v2/site/home") {
      if (state.fail) {
        return route.fulfill({
          status: 500,
          contentType: "application/json; charset=utf-8",
          body: FAIL_BODY,
        });
      }

      return respond({ notices: [], root_groups: [], group_catalog_map: {}, hero: {} });
    }

    return respond({ list: [], total: 0 });
  });
}

/** 商品配置页：只让报价接口失败，其余按正常返回 */
async function mockProductApi(page: Page, state: Switch) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "操作成功", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({ site_name: "测试站点", product_display_mode: "card" });
    }

    if (pathname.match(/^\/v2\/site\/products\/\d+\/quote$/)) {
      if (state.fail) {
        return route.fulfill({
          status: 500,
          contentType: "application/json; charset=utf-8",
          body: FAIL_BODY,
        });
      }

      return respond(buildQuote());
    }

    if (pathname.match(/^\/v2\/site\/products\/\d+\/stock$/)) {
      return respond({ stock: -1 });
    }

    if (pathname.startsWith("/v2/site/product-groups/")) {
      return respond({ list: [], total: 0 });
    }

    if (pathname.match(/^\/v2\/site\/products\/\d+$/)) {
      return respond({ product: detailProduct() });
    }

    return respond({ list: [], total: 0 });
  });
}

test("首页主体接口失败显示错误态，重试后恢复内容且不再挂骨架", async ({ page }) => {
  const state: Switch = { fail: true };
  await mockHomeApi(page, state);

  await page.goto("/", { waitUntil: "domcontentloaded" });

  const errorBox = page.locator(".home-load-error");
  await expect(errorBox).toBeVisible();
  await expect(errorBox).toContainText("首页内容加载失败");
  // 失败后不能继续停骨架：否则这层灰块就是用户看到的「永久加载」
  await expect(page.locator(".el-skeleton")).toHaveCount(0);

  state.fail = false;
  await page.getByRole("button", { name: "重新加载" }).click();

  await expect(page.locator(".home-load-error")).toHaveCount(0);
  await expect(page.locator(".home-page")).toBeVisible();
});

test("报价接口失败在费用面板给出提示与重试，重试成功后恢复可结算", async ({ page }) => {
  test.skip(test.info().project.name === "mobile", "断言桌面配置页费用面板，窄屏形态不同");

  const state: Switch = { fail: true };
  await mockProductApi(page, state);

  await page.goto(detailPath);
  await expect(page.locator(".pd-body")).toBeVisible();

  const quoteError = page.locator(".quote-error");
  await expect(quoteError).toBeVisible();
  await expect(quoteError).toContainText("费用计算失败");
  // 没有报价凭证时不可结算，错误提示要解释这个置灰
  await expect(page.locator(".checkout-bar-action")).toBeDisabled();

  state.fail = false;
  await quoteError.getByRole("button", { name: "重试" }).click();

  await expect(page.locator(".quote-error")).toHaveCount(0);
  await expect(page.locator(".checkout-bar-action")).toBeEnabled();
});
