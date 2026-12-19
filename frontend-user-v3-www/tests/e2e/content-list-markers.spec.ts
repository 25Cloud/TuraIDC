import { expect, test } from "@playwright/test";

/**
 * 公告/帮助正文的列表符号回归。
 *
 * 站长在后台正文里写「1. 维护时间」这种编号，正文是当 markdown 存在库里的，
 * 展示层也确实渲染出了 <ol>；但站点级 global.scss 给 ul/ol 设了
 * `list-style: none`（导航、栅格这类布局列表要用），正文继承下来就只剩缩进，
 * 编号整段消失——生产公告「泉州节点机房断电维护通知」实测如此。
 *
 * 这里用生产公告的原始正文片段断言：ol/ul 的 list-style-type 必须回到
 * decimal / disc，并且列表有真正的缩进。
 */

const NOTICE_DETAIL = {
  id: 1,
  title: "泉州节点机房断电维护通知",
  category_id: 1,
  category_name: "维护通知",
  publish_at: "2026-12-19 18:26:23",
  view_count: 58,
  content: [
    "尊敬的客户：",
    "接机房通知，泉州节点将进行机房断电维护，详情如下：",
    "",
    "1. 维护时间",
    "12 月 02 日 00:00 开始",
    "",
    "2. 预计时长",
    "8–12 小时",
    "",
    "补充说明：",
    "",
    "- 请提前备份数据",
    "- 维护期间节点无法开机",
  ].join("\n"),
};

async function mockSiteApi(page: import("@playwright/test").Page) {
  await page.route("**/api/v2/site/**", async (route) => {
    const pathname = new URL(route.request().url()).pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") return respond({ site_name: "测试站点" });
    if (pathname === "/v2/site/content/overview") return respond({});
    if (pathname === "/v2/site/notices/1") return respond(NOTICE_DETAIL);

    return respond({ list: [], total: 0 });
  });
}

test("公告正文的编号列表保留 1. 2. 序号与缩进", async ({ page }) => {
  await mockSiteApi(page);
  await page.goto("/notices/1", { waitUntil: "domcontentloaded" });

  const container = page.locator(".reader-content");
  await expect(container).toContainText("维护时间");

  const orderedList = container.locator("ol");
  await expect(orderedList).toHaveCount(1);
  await expect(orderedList.locator("li")).toHaveCount(2);
  await expect(orderedList.locator("li").first()).toContainText("维护时间");
  await expect(orderedList.locator("li").nth(1)).toContainText("预计时长");

  // 符号类型：ol 是 decimal，li 继承下来；reset 把 list-style 清成 none 时这里会是 none
  expect(
    await orderedList.evaluate((el) => getComputedStyle(el).listStyleType),
  ).toBe("decimal");
  expect(
    await orderedList
      .locator("li")
      .first()
      .evaluate((el) => getComputedStyle(el).listStyleType),
  ).toBe("decimal");

  // 短横线列表回到 disc，而不是同样只剩缩进
  const bulletList = container.locator("ul");
  await expect(bulletList.locator("li")).toHaveCount(2);
  expect(
    await bulletList.evaluate((el) => getComputedStyle(el).listStyleType),
  ).toBe("disc");

  // 列表必须真的缩进，否则序号会顶到正文左边界
  const indent = await orderedList.evaluate(
    (el) => Number.parseFloat(getComputedStyle(el).paddingLeft) || 0,
  );
  expect(indent).toBeGreaterThan(10);
});
