import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 商品试用：卡片角标、购买页周期与合计口径。
 *
 * 后端在 `pricing_entries` 里追加 `cycle=ontrial` 的条目（金额=试用价、设置费恒 0），
 * 前端据此渲染周期按钮。本用例锁住三件事：
 *   1. 卡片式目录在可试用商品上显示「试用 N 天 · ¥X」角标；
 *   2. 购买页周期选择里出现「试用 N 天」，且 0 元试用条目不会被「非零金额」过滤掉；
 *   3. 选中试用周期后，合计区显示「试用 N 天 ¥0.00」而不是误导性的「¥0.00 / 月」。
 */

const TYPE_SLUG = "web-hosting";
const GROUP_ID = 112;
const CHILD_GROUP_ID = 1030;
const PRODUCT_ID = 985;

const TRIAL_DAYS = 7;
const MONTHLY = "3.00";

const PRODUCT = {
  id: PRODUCT_ID,
  name: "美国高防主机-A",
  display_name: "美国高防主机-A",
  product_display_name: "美国高防主机-A",
  combined_display_name: "美国高防主机-A",
  product_type: "web_hosting",
  type: "web_hosting",
  type_label: "虚拟主机",
  product_type_label: "虚拟主机",
  service_type_code: "web_hosting",
  first_product_group_id: 3,
  first_product_group_code: "hosting",
  first_product_group_slug: TYPE_SLUG,
  first_product_group_name: "虚拟主机",
  second_product_group_id: GROUP_ID,
  second_product_group_name: "美国",
  third_product_group_id: CHILD_GROUP_ID,
  third_product_group_name: "高防",
  effective_product_group_id: CHILD_GROUP_ID,
  effective_product_group_level: 3,
  group_level_label: "三级分组",
  group_path: [
    { level: 1, level_label: "一级分组", id: 3, name: "虚拟主机", slug: TYPE_SLUG },
    { level: 2, level_label: "二级分组", id: GROUP_ID, name: "美国", slug: "us" },
    { level: 3, level_label: "三级分组", id: CHILD_GROUP_ID, name: "高防", slug: "ddos" },
  ],
  group_path_text: "虚拟主机 / 美国 / 高防",
  pricing: { monthly: MONTHLY },
  pricing_entries: [
    { cycle: "monthly", label: "月付", amount: MONTHLY, setup_fee: "0.00", total_amount: MONTHLY },
    {
      cycle: "ontrial",
      label: `试用 ${TRIAL_DAYS} 天`,
      amount: "0.00",
      setup_fee: "0.00",
      total_amount: "0.00",
      trial_days: TRIAL_DAYS,
    },
  ],
  primary_cycle: "monthly",
  primary_price: MONTHLY,
  setup_fee: "0.00",
  stock: -1,
  auto_setup: 1,
  trial: {
    enabled: true,
    days: TRIAL_DAYS,
    price: "0.00",
    once_per_user: true,
    cycle_type: "day",
    max_per_user: 1,
    num_rule: false,
    conditions: ["realname", "phone"],
  },
  spec_highlights: [],
  spec_highlight_text: "",
  description_html: "<ul><li>带宽: 100Mbps</li></ul>",
  config_options: [],
};

const GROUP_PAYLOAD = {
  id: GROUP_ID,
  parent_id: 3,
  product_type: "web_hosting",
  product_type_id: 3,
  product_type_label: "虚拟主机",
  first_product_group_id: 3,
  first_product_group_code: "hosting",
  first_product_group_slug: TYPE_SLUG,
  first_product_group_name: "虚拟主机",
  second_product_group_id: GROUP_ID,
  second_product_group_name: "美国",
  third_product_group_id: null,
  third_product_group_name: null,
  effective_product_group_id: GROUP_ID,
  effective_product_group_level: 2,
  group_level_label: "二级分组",
  group_path: PRODUCT.group_path.slice(0, 2),
  group_path_text: "虚拟主机 / 美国",
  service_type_code: "web_hosting",
  name: "美国",
  slogan: "",
  slug: "美国",
  children_count: 1,
  children: [
    {
      id: CHILD_GROUP_ID,
      parent_id: GROUP_ID,
      level: 3,
      name: "高防",
      slug: "ddos",
      product_type: "web_hosting",
      product_type_label: "虚拟主机",
      effective_product_group_id: CHILD_GROUP_ID,
      effective_product_group_level: 3,
      group_path: PRODUCT.group_path,
      group_path_text: PRODUCT.group_path_text,
      products_count: 1,
      children: [],
    },
  ],
};

const TYPE_PAYLOAD = {
  id: 3,
  value: "hosting",
  slug: TYPE_SLUG,
  label: "虚拟主机",
  product_type: "web_hosting",
  product_type_label: "虚拟主机",
  product_type_icon: "",
  group_count: 1,
  product_count: 1,
};

const CHILD_PAYLOAD = {
  id: CHILD_GROUP_ID,
  parent_id: GROUP_ID,
  level: 3,
  name: "高防",
  slug: "ddos",
  product_type: "web_hosting",
  product_type_label: "虚拟主机",
  effective_product_group_id: CHILD_GROUP_ID,
  effective_product_group_level: 3,
  group_path: PRODUCT.group_path,
  group_path_text: PRODUCT.group_path_text,
  products_count: 1,
  children: [],
};

async function mockSiteApi(page: Page) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    // 请求路径带 /api 前缀（/api/v2/site/...），比较口径统一去掉
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "操作成功", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({ site_name: "测试站点", product_display_mode: "card" });
    }
    if (pathname === "/v2/site/product-types") {
      return respond({ list: [TYPE_PAYLOAD] });
    }
    if (pathname === "/v2/site/product-purchase-context") {
      return respond({ types: [TYPE_PAYLOAD], root_groups: [GROUP_PAYLOAD], root_groups_total: 1, root_groups_page: 1 });
    }
    if (pathname === "/v2/site/product-groups") {
      return respond({ list: [GROUP_PAYLOAD], total: 1 });
    }
    if (pathname === `/v2/site/product-groups/${GROUP_ID}/children`) {
      return respond({ list: [CHILD_PAYLOAD], total: 1 });
    }
    if (
      pathname === `/v2/site/product-groups/${GROUP_ID}/catalog` ||
      pathname === `/v2/site/product-groups/${CHILD_GROUP_ID}/catalog`
    ) {
      return respond({
        effective_product_group_id: GROUP_ID,
        effective_product_group_level: 2,
        children: [CHILD_PAYLOAD],
        items_by_group: [
          { effective_product_group_id: GROUP_ID, effective_product_group_level: 2, products: [] },
          { effective_product_group_id: CHILD_GROUP_ID, effective_product_group_level: 3, products: [PRODUCT] },
        ],
      });
    }
    if (pathname === `/v2/site/product-groups/${GROUP_ID}`) {
      return respond({ group: GROUP_PAYLOAD });
    }
    if (pathname === `/v2/site/product-groups/${GROUP_ID}/products`) {
      return respond({ list: [PRODUCT], total: 1 });
    }
    if (pathname === `/v2/site/product-groups/${CHILD_GROUP_ID}/products`) {
      return respond({ list: [PRODUCT], total: 1 });
    }
    if (pathname === `/v2/site/products/${PRODUCT_ID}/stock`) {
      return respond({ stock: -1 });
    }
    if (pathname === `/v2/site/products/${PRODUCT_ID}/quote`) {
      // 正式报价：试用周期总价为 0（配置项与设置费都不计）
      return respond({
        base_amount: "0.00",
        setup_fee: "0.00",
        config_amount: "0.00",
        total_amount: "0.00",
        billing_cycle: "ontrial",
      });
    }
    if (pathname === `/v2/site/products/${PRODUCT_ID}`) {
      return respond({ product: PRODUCT });
    }
    if (pathname === "/v2/site/notices" || pathname === "/v2/site/help-articles") {
      return respond({ list: [] });
    }
    if (pathname === "/v2/site/config") {
      return respond({ site_name: "测试站点" });
    }

    return respond({});
  });
}

test.describe("商品试用展示", () => {
  test("卡片式目录显示试用角标（试用天数 + 试用价）", async ({ page }) => {
    test.skip(test.info().project.name === "mobile", "卡片式目录为桌面形态，窄屏差异由窄视口巡检覆盖");
    await mockSiteApi(page);


    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}`);
    await expect(page.locator(".product-card-grid")).toBeVisible();

    const badge = page.locator(".product-card").first().locator(".product-card-trial");
    await expect(badge).toBeVisible();
    await expect(badge).toContainText(`试用 ${TRIAL_DAYS} 天`);
    await expect(badge).toContainText("¥0.00");
  });

  test("购买页出现试用周期且合计显示试用天数", async ({ page }) => {
    test.skip(test.info().project.name === "mobile", "桌面配置页布局，窄屏由窄视口巡检覆盖");
    await mockSiteApi(page);

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`);
    // 卡片式为独立配置页（.pd-page），列表式才是内联 .config-area——两处共用同一套
    // pricingEntries / cost-price-wrap，选定容器 whichever 可见即可
    await expect(page.locator(".pd-page, .config-area").first()).toBeVisible();

    const trialBtn = page.locator(".cycle-btn").filter({ hasText: `试用 ${TRIAL_DAYS} 天` });
    await expect(trialBtn).toHaveCount(1);

    await trialBtn.click();

    // 选中试用后：统一结算栏显示「试用 N 天」，且不再渲染「/月」周期后缀
    const total = page.locator(".checkout-bar-price");
    await expect(total).toContainText(`试用 ${TRIAL_DAYS} 天`);
    await expect(total).toContainText("¥0.00");
    await expect(total).not.toContainText("/月");

    // 试用资格提示（对齐魔方 pay_ontrial_condition）：选中试用后必须说明需要什么
    const hint = page.locator(".cycle-trial-hint");
    await expect(hint).toBeVisible();
    await expect(hint).toContainText("试用需要");
    await expect(hint).toContainText("实名认证");
    await expect(hint).toContainText("手机验证");
  });
});
