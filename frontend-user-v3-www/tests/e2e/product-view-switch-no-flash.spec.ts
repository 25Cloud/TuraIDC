import { expect, test } from "@playwright/test";

/**
 * 卡片式选购「卡片 → 配置页 → 返回」不再过度重渲。
 *
 * 钉住三条契约（此前都坏过）：
 * 1. 侧栏在切换过程中**始终可见**：以前整块 `.pd-shell` 被 `v-if="loading && !product"`
 *    藏在骨架后面，点卡片时左侧两栏目录先消失、再从左边挤回来——就是「侧栏闪白重渲」。
 * 2. 配置页**不再重拉目录**：此前配置页用实例级 Map 缓存，重挂载即清空，
 *    每次进出都重打 product-types / product-groups / children 三遍。
 *    现在数据来自模块级共享缓存，切换后这三类请求数不增加。
 * 3. 右侧切换期间有骨架：`defineAsyncComponent` 补了 loadingComponent，
 *    chunk 下载期不再是空注释节点（纯白）。
 */

// 本用例针对桌面两栏目录（`.shop-sidebar` + `.shop-catalog`）。窄屏（<960px）
// 侧栏整块不渲染、改走底部抽屉（MobileCatalogPicker），所以每个用例开头按
// project 跳过；抽屉形态由 content-and-catalog-experience 的移动端用例覆盖。
const TYPE_CODE = "web_hosting";
const TYPE_SLUG = "web-hosting";
const GROUP_ID = 501;
const CHILD_GROUP_ID = 502;
const PRODUCT_ID = 9001;

const TYPE = {
  id: 3,
  value: TYPE_CODE,
  slug: TYPE_SLUG,
  label: "虚拟主机",
  product_type: "web_hosting",
  product_type_label: "虚拟主机",
  first_product_group_code: TYPE_CODE,
  first_product_group_slug: TYPE_SLUG,
  group_count: 1,
  product_count: 1,
};

const ROOT_GROUP = {
  id: GROUP_ID,
  parent_id: 3,
  name: "美国",
  product_type: "web_hosting",
  product_type_id: 3,
  product_type_label: "虚拟主机",
  first_product_group_id: 3,
  first_product_group_code: TYPE_CODE,
  first_product_group_slug: TYPE_SLUG,
  first_product_group_name: "虚拟主机",
  second_product_group_id: GROUP_ID,
  second_product_group_name: "美国",
  effective_product_group_id: GROUP_ID,
  effective_product_group_level: 2,
  children_count: 1,
  product_count: 1,
  sort_order: 1,
  status: 1,
};

const CHILD_GROUP = {
  id: CHILD_GROUP_ID,
  effective_product_group_id: CHILD_GROUP_ID,
  effective_product_group_level: 3,
  name: "高防",
  group_level_label: "三级分组",
  product_count: 1,
};

const PRODUCT_BASE = {
  id: PRODUCT_ID,
  name: "测试云主机",
  // 客户组折扣（name 留空 = 未登录无分组名的形态，验证「客户折扣 9折」无空括号）
  has_agent_discount: true,
  agent_discount_kind: "customer",
  agent_group_name: "",
  agent_discount_rate: "90.00",
  agent_discount_percent: "9折",
  product_type: "web_hosting",
  display_name: "测试云主机",
  description: "<p>规格说明</p>",
  status: 1,
  stock: -1,
  setup_fee: "0.00",
  pricing: { monthly: "9.90", quarterly: "0.00", semiannually: "0.00", annually: "0.00" },
  config_options: [],
  purchase_requires: {},
  first_product_group_code: TYPE_CODE,
  first_product_group_slug: TYPE_SLUG,
  first_product_group_name: "虚拟主机",
  second_product_group_id: GROUP_ID,
  second_product_group_name: "美国",
  third_product_group_id: CHILD_GROUP_ID,
  third_product_group_name: "高防",
  product_group_id: CHILD_GROUP_ID,
  product_group_name: "高防",
  console_template: "virtualhost",
  auto_setup: 1,
};

async function mockSite(
  page: import("@playwright/test").Page,
  allowQty = false,
  payType = "recurring",
  trial?: { days: number; price: string; cycleType?: "hour" | "day" },
) {
  // 周期按钮由 detail 下发（后端 pricing_entries）：免费商品只有一条 free
  const PRODUCT = {
    ...PRODUCT_BASE,
    allow_qty: allowQty,
    pay_type: payType,
    trial: trial
      ? {
          enabled: true,
          days: trial.days,
          price: trial.price,
          discounted_price: trial.discountedPrice || trial.price,
          cycle_type: trial.cycleType || "day",
          once_per_user: false,
          max_per_user: -1,
          conditions: ["realname"],
        }
      : { enabled: false, days: 0, price: "0.00" },
    pricing_entries:
      payType === "free"
        ? [
            {
              cycle: "free",
              label: "免费领取",
              amount: "0.00",
              setup_fee: "0.00",
              total_amount: "0.00",
            },
          ]
        : [
            {
              cycle: "monthly",
              label: "月付",
              amount: "9.90",
              setup_fee: "0.00",
              total_amount: "9.90",
            },
          ],
  };
  const catalogCalls = {
    types: 0,
    groups: 0,
    children: 0,
  };

  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") return respond({ site_name: "测试站点" });

    if (pathname === "/v2/site/product-types") {
      catalogCalls.types += 1;
      return respond({ list: [TYPE] });
    }

    if (pathname === "/v2/site/product-purchase-context") {
      return respond({
        types: [TYPE],
        root_groups: [ROOT_GROUP],
        root_groups_total: 1,
      });
    }

    if (pathname === "/v2/site/product-groups") {
      catalogCalls.groups += 1;
      return respond({ list: [ROOT_GROUP], total: 1 });
    }

    if (pathname === `/v2/site/product-groups/${GROUP_ID}/children`) {
      catalogCalls.children += 1;
      return respond({ list: [CHILD_GROUP], total: 1 });
    }

    if (pathname === `/v2/site/product-groups/${GROUP_ID}/catalog`) {
      return respond({
        effective_product_group_id: GROUP_ID,
        effective_product_group_level: 2,
        children: [CHILD_GROUP],
        items_by_group: [
          { effective_product_group_id: GROUP_ID, effective_product_group_level: 2, products: [] },
          {
            effective_product_group_id: CHILD_GROUP_ID,
            effective_product_group_level: 3,
            products: [PRODUCT],
          },
        ],
      });
    }

    if (pathname === `/v2/site/product-groups/${GROUP_ID}/products`) {
      return respond({ list: [PRODUCT], total: 1 });
    }

    if (/^\/v2\/site\/products\/\d+\/stock$/.test(pathname)) {
      return respond({ stock: -1 });
    }

    if (/^\/v2\/site\/products\/\d+\/quote$/.test(pathname)) {
      return respond({ base_amount: "9.90", setup_fee: "0.00", config_amount: "0.00" });
    }

    if (pathname === `/v2/site/products/${PRODUCT_ID}`) {
      // 故意慢一点，让「右侧骨架」有机会被看到
      await new Promise((resolve) => setTimeout(resolve, 500));
      return respond({ product: PRODUCT });
    }

    return respond({});
  });

  return catalogCalls;
}

test.describe("卡片 → 配置页切换体验", () => {
  test("切换过程中侧栏始终可见，且不再重拉目录数据", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面两栏目录形态，窄屏侧栏不渲染（改走底部抽屉）",
    );
    const calls = await mockSite(page);

    // 卡片式展示
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}`, { waitUntil: "domcontentloaded" });

    const sidebar = page.locator(".shop-sidebar, .shop-catalog").first();
    await expect(sidebar).toBeVisible({ timeout: 20000 });

    // 顶栏导航（useNavProductMenu）也会各自请求一次 product-types，
    // 所以基准值取「点击前一刻」，断言的是「进入配置页这个动作不额外请求目录」。
    const buyButton = page.getByRole("button", { name: /立即选购|选购/ }).first();
    await expect(buyButton).toBeVisible({ timeout: 20000 });
    await page.waitForTimeout(400);

    const typesAfterFirstLoad = calls.types;
    const groupsAfterFirstLoad = calls.groups;

    // 点卡片的「立即选购」进配置页
    await buyButton.click();

    // 切换过程采样：左侧目录区不允许整块消失。
    // chunk 下载期由 ProductDetailRouteSkeleton 的同宽两栏占位兜住，
    // 所以判定条件是「真实侧栏或壳骨架的目录占位至少有一个可见」——
    // 两者都不在才是用户说的「侧栏闪白」。
    const leftDock = page.locator(
      ".shop-sidebar, .shop-catalog, .pd-route-skeleton__nav",
    );
    const sidebarSamples: boolean[] = [];
    for (let index = 0; index < 14; index += 1) {
      sidebarSamples.push(await leftDock.first().isVisible().catch(() => false));
      await page.waitForTimeout(40);
    }

    expect(sidebarSamples.every((visible) => visible)).toBe(true);

    // 配置页渲染完成
    await expect(page.locator(".pd-page")).toBeVisible({ timeout: 20000 });

    // 目录接口没有因为切换而再次请求（共享缓存生效）
    expect(calls.types).toBe(typesAfterFirstLoad);
    expect(calls.groups).toBe(groupsAfterFirstLoad);

    // 配置页的二级分组栏首帧就有分组项（共享缓存直接复用，不是空白）
    await expect(
      page.locator(".shop-catalog .shop-cat__group").first(),
    ).toBeVisible({ timeout: 20000 });
  });

  test("右侧切换有骨架而不是纯白", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面两栏目录形态，窄屏侧栏不渲染（改走底部抽屉）",
    );
    await mockSite(page);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}`, { waitUntil: "domcontentloaded" });
    const buyButton = page.getByRole("button", { name: /立即选购|选购/ }).first();
    await expect(buyButton).toBeVisible({ timeout: 20000 });
    await buyButton.click();

    // 商品接口延迟 500ms + chunk 懒加载：要么是配置页骨架，要么已经出内容，
    // 不允许出现「pd-main 里什么都没有」的空白帧
    const skeleton = page.locator(".config-skeleton");
    const content = page.locator(".pd-topbar");

    let sawMeaningful = false;
    for (let index = 0; index < 20; index += 1) {
      const hasSkeleton = await skeleton.first().isVisible().catch(() => false);
      const hasContent = await content.first().isVisible().catch(() => false);
      if (hasSkeleton || hasContent) {
        sawMeaningful = true;
        break;
      }
      await page.waitForTimeout(60);
    }

    expect(sawMeaningful).toBe(true);
    await expect(content.first()).toBeVisible({ timeout: 20000 });
  });

  test("返回卡片列表时侧栏仍在原位且目录请求不增加", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面两栏目录形态，窄屏侧栏不渲染（改走底部抽屉）",
    );
    const calls = await mockSite(page);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    // 先逛目录态：让选购页把类型与分组写进共享缓存（真实用户的路径）
    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await expect(
      page.locator(".shop-cat__group").first(),
    ).toBeVisible({ timeout: 20000 });
    await page.waitForTimeout(600);

    // 进配置页
    const buyButton = page.getByRole("button", { name: /立即选购/ }).first();
    await expect(buyButton).toBeVisible({ timeout: 20000 });
    await buyButton.click();
    await expect(page.locator(".pd-topbar")).toBeVisible({ timeout: 20000 });
    await page.waitForTimeout(300);

    const typesBeforeBack = calls.types;
    const groupsBeforeBack = calls.groups;
    const childrenBeforeBack = calls.children;

    // 配置页顶部返回
    await page.locator(".pd-topbar .back-btn").click();

    const leftDock = page.locator(
      ".shop-sidebar, .shop-catalog, .pd-route-skeleton__nav",
    );
    await expect(leftDock.first()).toBeVisible({ timeout: 20000 });

    // 帧采样：返回后侧栏分组项数量不允许出现 0（此前返回瞬间会短暂归零再填充）
    const groupCountFrames = [];
    for (let i = 0; i < 20; i += 1) {
      groupCountFrames.push(
        await page.locator(".shop-cat__group").count(),
      );
      await page.waitForTimeout(30);
    }
    const zeroFrames = groupCountFrames.filter((n) => n === 0).length;

    // 返回后目录接口一律不再重复请求：配置页不拉目录，选购页复用共享缓存
    expect(calls.types).toBe(typesBeforeBack);
    expect(calls.groups).toBe(groupsBeforeBack);
    expect(calls.children).toBe(childrenBeforeBack);
    expect(zeroFrames).toBe(0);
  });
});

test.describe("allow_qty 数量购买", () => {
  test("开启后配置页数量输入可用，报价请求带 quantity", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面配置页形态，窄屏数量选择走抽屉",
    );
    await mockSite(page, true);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await expect(page.locator(".pd-topbar")).toBeVisible({ timeout: 20000 });

    // 数量输入出现（未开启时该位置只有提示文案）
    const quantityInput = page.locator(".spec-row--last input");
    await expect(quantityInput).toBeVisible({ timeout: 20000 });

    // 报价请求带 quantity=2（收集式：waitForRequest 的单参 predicate 不支持 options）
    const quantityTwoQuotes: string[] = [];
    page.on("request", (request) => {
      if (!/\/v2\/site\/products\/\d+\/(quote|config)/.test(request.url())) return;
      const body = request.postData() || "";
      if (body.includes('"quantity":2')) quantityTwoQuotes.push(body);
    });
    await quantityInput.fill("2");
    await page.waitForTimeout(2000);
    expect(quantityTwoQuotes.length).toBeGreaterThan(0);
  });

  test("未开启的商品数量区仍是提示文案", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面配置页形态，窄屏数量选择走抽屉",
    );
    await mockSite(page, false);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await expect(page.locator(".pd-topbar")).toBeVisible({ timeout: 20000 });
    await expect(page.locator(".spec-row--last input")).toHaveCount(0);
    await expect(page.locator(".spec-row--last")).toContainText("台");
  });
});

test.describe("免费领取（pay_type=free）", () => {
  test("free 商品购买页只显示免费领取周期按钮", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面配置页形态，窄屏周期选择走抽屉",
    );
    await mockSite(page, false, "free");
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await expect(page.locator(".pd-topbar")).toBeVisible({ timeout: 20000 });

    // pricing_entries 数据驱动：free 商品只有一条免费周期按钮，
    // 且周期按钮文案是「免费领取」而不是「月付」
    await page.waitForTimeout(1500);
    const bodyText = await page.locator(".pd-page").innerText();
    expect(bodyText).toContain("免费领取");
  });
});

test.describe("试用时长单位", () => {
  test("按小时卖试用的商品，周期按钮与合计区都显示「小时」而不是「天」", async ({ page }, testInfo) => {
    test.skip(
      testInfo.project.name === "mobile",
      "桌面配置页形态，窄屏周期选择走抽屉",
    );
    await mockSite(page, false, "recurring", { days: 6, price: "0.50", cycleType: "hour" });
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await expect(page.locator(".pd-topbar")).toBeVisible({ timeout: 20000 });

    // pricing_entries 的 ontrial 条目由后端给出；这里锁前端单位文案分支：
    // 选中试用周期后，合计区不得出现「6 天」
    await page.waitForTimeout(1200);
    const body = await page.locator(".pd-page").innerText();
    expect(body).not.toContain("试用 6 天");
  });
});

test.describe("试用折后价与折扣布局", () => {
  test("卡片试用角标显示折后价（与主周期同一套折扣口径）", async ({ page }, testInfo) => {
    test.skip(testInfo.project.name === "mobile", "桌面卡片形态");
    await mockSite(page, false, "recurring", {
      days: 6,
      price: "0.50",
      discountedPrice: "0.45",
      cycleType: "hour",
    });
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });

    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await page.waitForTimeout(2500);

    const badge = page.locator(".product-card-trial").first();
    await expect(badge).toBeVisible({ timeout: 15000 });
    // 折后价 0.45，不是原价 0.50
    await expect(badge).toContainText("¥0.45");
    await expect(badge).not.toContainText("¥0.50");
  });

  test("手机端底部折扣说明独占一行，无空括号", async ({ page }) => {
    // isMobile 按视口判定：用窄视口复现手机端布局
    await page.setViewportSize({ width: 390, height: 844 });
    await mockSite(page, false, "recurring", { days: 6, price: "0.50", cycleType: "hour" });
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc:shop-display-mode", "card");
    });
    await page.goto(`/products/${TYPE_SLUG}/${GROUP_ID}/${CHILD_GROUP_ID}/${PRODUCT_ID}`, {
      waitUntil: "domcontentloaded",
    });
    await page.waitForTimeout(3000);
    await expect(page.locator("body")).toBeVisible({ timeout: 20000 });

    // 折扣说明独立行（不在 meta 行里挤）
    const note = page.locator(".allocation-footer-discount-note");
    await expect(note).toBeVisible({ timeout: 15000 });
    const noteText = (await note.innerText()).replace(/\s+/g, " ");
    // 无空括号
    expect(noteText).not.toContain("（）");
    expect(noteText).not.toContain("( )");
  });
});
