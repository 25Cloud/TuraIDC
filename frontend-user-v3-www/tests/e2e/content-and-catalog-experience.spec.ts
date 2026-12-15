import { expect, test } from "@playwright/test";

/**
 * www 内容页（公告 / 帮助）与选购侧栏的体验回归：
 *
 * 1. 详情页/列表页在超宽屏下必须有 1200px 容器，不再左右贴边铺满视口
 * 2. 发布时间展示后台配置的 publish_at，而不是 updated_at（编辑一次就漂移）
 * 3. 侧栏三级分组骨架条数 = 父级 children_count，出数据时高度零变化
 * 4. 移动端菜单的三级分组骨架同样按 group_count 渲染
 *
 * 公告与帮助复用同一个 ContentDetailPage / ContentListPage，所以两条路由各测一遍
 * 才能证明「share 的问题一起修好了」。
 */

const CONTENT_TYPES = [
  { label: "公告", listPath: "/notices", detailPath: "/notices/1", apiBase: "/v2/site/notices" },
  { label: "帮助", listPath: "/help", detailPath: "/help/1", apiBase: "/v2/site/help-articles" },
];

const ARTICLE = {
  id: 1,
  title: "内容页体验回归",
  content: "<p>正文段落</p>",
  view_count: 10,
  // 后台配置的发布时间（早于 updated_at）
  publish_at: "2026-12-01 09:00:00",
  last_published_at: "2026-12-01 09:00:00",
  created_at: "2026-11-20 09:00:00",
  // 编辑过正文：此前详情页会把这个时间当成发布时间
  updated_at: "2026-12-10 18:00:00",
  category_id: 7,
  category_name: "产品动态",
};

async function mockSite(page: import("@playwright/test").Page, apiBase: string) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") return respond({ site_name: "测试站点" });
    if (pathname === "/v2/site/content/overview") {
      return respond({ notice_categories: [], help_categories: [], notices: [], help_articles: [] });
    }
    if (pathname === apiBase) {
      return respond({
        list: [
          {
            id: 1,
            title: ARTICLE.title,
            excerpt: "摘要",
            category_id: 7,
            category_name: ARTICLE.category_name,
            publish_at: ARTICLE.publish_at,
            view_count: ARTICLE.view_count,
          },
        ],
        total: 1,
        categories: [],
      });
    }
    if (pathname === `${apiBase}/1`) return respond({ article: ARTICLE });
    if (pathname === "/v2/site/product-types") return respond({ list: [] });
    if (pathname === "/v2/site/product-groups") return respond({ list: [], total: 0 });
    return respond({});
  });
}

for (const contentType of CONTENT_TYPES) {
  test(`${contentType.label}详情页：超宽屏保持 1200px 容器并有左右留白`, async ({ page }) => {
    await mockSite(page, contentType.apiBase);
    await page.setViewportSize({ width: 2560, height: 1200 });
    await page.goto(contentType.detailPath, { waitUntil: "domcontentloaded" });
    await expect(page.getByRole("heading", { name: ARTICLE.title })).toBeVisible({ timeout: 20000 });

    const metrics = await page.locator(".content-reader-page").evaluate((el) => {
      const rect = el.getBoundingClientRect();
      return {
        width: Math.round(rect.width),
        left: Math.round(rect.left),
        right: Math.round(window.innerWidth - rect.right),
      };
    });

    // 1200px 上限（超宽屏不再铺满）
    expect(metrics.width).toBeLessThanOrEqual(1200);
    expect(metrics.width).toBeGreaterThan(1100);
    // 两侧都有明显留白（不再贴边）；纵向滚动条会占十几像素，
    // 所以不要求左右绝对相等，只要求都不小于 500px
    expect(metrics.left).toBeGreaterThanOrEqual(500);
    expect(metrics.right).toBeGreaterThanOrEqual(500);
  });

  test(`${contentType.label}列表页：与详情页同一容器宽度`, async ({ page }) => {
    await mockSite(page, contentType.apiBase);
    await page.setViewportSize({ width: 2560, height: 1200 });
    await page.goto(contentType.listPath, { waitUntil: "domcontentloaded" });
    await expect(page.getByText(ARTICLE.title).first()).toBeVisible({ timeout: 20000 });

    const width = await page
      .locator(".content-list-page")
      .evaluate((el) => Math.round(el.getBoundingClientRect().width));

    expect(width).toBeLessThanOrEqual(1200);
    expect(width).toBeGreaterThan(1100);
  });

  test(`${contentType.label}详情页：发布时间用后台配置值，不用 updated_at`, async ({ page }) => {
    await mockSite(page, contentType.apiBase);
    await page.goto(contentType.detailPath, { waitUntil: "domcontentloaded" });
    await expect(page.getByRole("heading", { name: ARTICLE.title })).toBeVisible({ timeout: 20000 });

    const meta = await page.locator(".reader-meta").innerText();
    // 展示配置的 2026-12-01，而不是编辑时间 2026-12-10
    expect(meta).toContain("2026-12-01");
    expect(meta).not.toContain("2026-12-10");
  });
}

test("选购页侧栏：三级分组骨架条数取 children_count，出数据零跳动", async ({ page }, testInfo) => {
  // 桌面两栏目录专属：窄屏侧栏不渲染，形态由移动端用例覆盖
  test.skip(
    testInfo.project.name === "mobile",
    "桌面两栏目录形态，窄屏侧栏不渲染",
  );
  const TYPE = {
    id: 3,
    value: "cloud_server",
    slug: "cloud-server",
    label: "云服务器",
    product_type: "cloud_server",
    product_type_label: "云服务器",
    first_product_group_code: "cloud_server",
    group_count: 2,
    product_count: 12,
  };
  const rootGroup = (id: number, name: string, childCount: number) => ({
    id,
    parent_id: 3,
    product_type: "cloud_server",
    product_type_id: 3,
    product_type_label: "云服务器",
    first_product_group_id: 3,
    first_product_group_code: "cloud_server",
    first_product_group_name: "云服务器",
    second_product_group_id: id,
    second_product_group_name: name,
    effective_product_group_id: id,
    effective_product_group_level: 2,
    name,
    group_level_label: "二级分组",
    children_count: childCount,
    product_count: 6,
    sort_order: id,
    status: 1,
  });
  const GROUP_A = rootGroup(101, "云服务器", 7);
  const GROUP_B = rootGroup(102, "轻量应用", 2);

  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") return respond({ site_name: "测试站点" });
    if (pathname === "/v2/site/product-types") return respond({ list: [TYPE] });
    if (pathname === "/v2/site/product-purchase-context") {
      return respond({ types: [TYPE], root_groups: [GROUP_A, GROUP_B], root_groups_total: 2 });
    }
    if (pathname === "/v2/site/product-groups") {
      return respond({ list: [GROUP_A, GROUP_B], total: 2 });
    }
    if (/^\/v2\/site\/product-groups\/\d+\/catalog$/.test(pathname)) {
      // 慢一点，保证骨架被测量到
      await new Promise((resolve) => setTimeout(resolve, 900));
      const id = Number(pathname.split("/")[4]);
      const count = id === 101 ? 7 : 2;
      return respond({
        effective_product_group_id: id,
        effective_product_group_level: 2,
        children: Array.from({ length: count }, (_, index) => ({
          id: id * 10 + index,
          effective_product_group_id: id * 10 + index,
          effective_product_group_level: 3,
          name: `三级分组 ${id}-${index + 1}`,
          group_level_label: "三级分组",
          product_count: 1,
        })),
        items_by_group: [
          { effective_product_group_id: id, effective_product_group_level: 2, products: [] },
          { effective_product_group_id: id * 10, effective_product_group_level: 3, products: [] },
        ],
      });
    }
    if (/^\/v2\/site\/product-groups\/\d+\/products$/.test(pathname)) {
      return respond({ list: [], total: 0 });
    }
    return respond({});
  });

  await page.goto("/products", { waitUntil: "domcontentloaded" });

  // 点「轻量应用」：它 children_count=2，此前骨架固定画 3 行
  const groupButton = page.locator(".shop-cat__group").filter({ hasText: "轻量应用" }).first();
  await expect(groupButton).toBeVisible({ timeout: 20000 });
  await groupButton.click();

  const skeleton = page.locator(".shop-cat__children-skeleton");
  await expect(skeleton).toBeVisible({ timeout: 15000 });
  const skeletonRows = await page.locator(".shop-cat__child-skeleton").count();
  const skeletonHeight = await skeleton.evaluate((el) =>
    Math.round(el.getBoundingClientRect().height),
  );

  // 骨架条数必须等于父级 children_count（不是固定的 3）
  expect(skeletonRows).toBe(2);

  const list = page.locator(".shop-cat__children-list");
  await expect(list).toBeVisible({ timeout: 8000 });
  const listHeight = await list.evaluate((el) => Math.round(el.getBoundingClientRect().height));

  // 出数据时高度零变化
  expect(listHeight).toBe(skeletonHeight);
});

test("移动端菜单：三级分组骨架条数取 group_count", async ({ page }) => {
  const TYPE = {
    id: 3,
    value: "cloud_server",
    slug: "cloud-server",
    label: "云服务器",
    product_type: "cloud_server",
    product_type_label: "云服务器",
    first_product_group_code: "cloud_server",
    group_count: 5,
    product_count: 12,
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
    if (pathname === "/v2/site/product-types") return respond({ list: [TYPE] });
    if (pathname === "/v2/site/product-purchase-context") {
      return respond({ types: [TYPE], root_groups: [], root_groups_total: 0 });
    }
    if (pathname === "/v2/site/product-groups") {
      // 慢一点，让骨架出现
      await new Promise((resolve) => setTimeout(resolve, 900));
      return respond({
        list: Array.from({ length: 5 }, (_, index) => ({
          id: 200 + index,
          parent_id: 3,
          name: `二级分组 ${index + 1}`,
          product_type: "cloud_server",
          product_type_id: 3,
          first_product_group_id: 3,
          first_product_group_code: "cloud_server",
          second_product_group_id: 200 + index,
          effective_product_group_id: 200 + index,
          effective_product_group_level: 2,
          children_count: 0,
          product_count: 1,
          status: 1,
        })),
        total: 5,
      });
    }
    return respond({});
  });

  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto("/products", { waitUntil: "domcontentloaded" });

  // 打开汉堡菜单
  await page.locator(".mobile-menu-toggle").click();
  // 展开第一个一级分类，触发分组请求（900ms 延迟内是骨架）
  const firstType = page.locator(".mobile-second-level-item").first();
  await expect(firstType).toBeVisible();
  await firstType.click();

  const skeletonRows = page.locator(".mobile-menu-skeleton__sub-row");
  await expect(skeletonRows.first()).toBeVisible();
  // 真实列表 = 1 条「查看全部」+ group_count(5) 条分组 → 骨架 6 行，
  // 少算查看全部那一行就会在数据回来时跳一次
  await expect(skeletonRows).toHaveCount(6);

  // 骨架块与随后出现的真实列表等高（行数 + 行高都对齐才算修好）
  const skeletonHeight = await page
    .locator(".mobile-third-level-list--skeleton")
    .evaluate((el) => Math.round(el.getBoundingClientRect().height));
  const realList = page.locator(".mobile-third-level-list").first();
  await expect(realList).toBeVisible({ timeout: 15000 });
  const realHeight = await realList.evaluate((el) =>
    Math.round(el.getBoundingClientRect().height),
  );
  expect(Math.abs(realHeight - skeletonHeight)).toBeLessThanOrEqual(4);
});
