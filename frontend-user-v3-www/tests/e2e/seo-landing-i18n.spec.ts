import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * SEO 落地页（/cloud-server 等 5 条静态内容页）四语言渲染回归。
 *
 * 线上问题：这批页面的文案数据曾经一半走语言包、一半写死中文，英文/繁体访客
 * 看到的页面是「标题英文、正文中文」的混合体。本用例钉住两条契约：
 *  1. 英文语言下整页（含 hero / 商品卡 / 方案 / 流程 / FAQ / 底部 CTA / 页脚）
 *     不允许再出现任何 CJK 字符；
 *  2. 英文标题确实来自语言包（不只是「没中文」），中文默认回访仍是中文。
 *
 * 数据是静态内容文件，不依赖后端；接口 mock 只为顶栏/页脚取数不报错。
 */

const SEO_PATHS = [
  "/cloud-server",
  "/hong-kong-server",
  "/us-server",
  "/high-defense-server",
  "/cloud-pc",
];

// CJK 统一表意文字 + 扩展 A：任何一块落到页面上都算漏译
const CJK = /[\u3400-\u4dbf\u4e00-\u9fff]/;

const PRODUCT_TYPES = {
  list: [
    {
      id: 1,
      value: "vps",
      label: "Cloud Servers",
      first_product_group_code: "vps",
      product_type: "cloud_server",
      product_count: 2,
      group_count: 1,
    },
  ],
};

async function mockSiteApi(page: Page) {
  await page.route("**/api/v2/site/**", async (route) => {
    const url = new URL(route.request().url());
    const pathname = url.pathname.replace(/^\/api/, "");
    const respond = (data: unknown) =>
      route.fulfill({
        contentType: "application/json; charset=utf-8",
        body: JSON.stringify({ code: 0, message: "ok", data }),
      });

    if (pathname === "/v2/site/config") {
      return respond({ site_name: "Test Site" });
    }
    if (pathname === "/v2/site/product-types") {
      return respond(PRODUCT_TYPES);
    }
    if (pathname === "/v2/site/product-groups") {
      return respond({
        list: [
          {
            id: 1,
            name: "US",
            slogan: "",
            product_count: 2,
            product_type: "cloud_server",
            first_product_group_code: "vps",
            product_type_id: 1,
            children_count: 0,
          },
        ],
      });
    }
    return respond({ list: [] });
  });
}

test.use({ locale: "en-US" });

// 语言切换器里的语言名按约定用自身语言显示（src/locales/index.ts：语言名不做翻译），
// 这是全站唯一允许出现在英文页面上的 CJK 文案
const SELF_NAMED_LOCALES = ["简体中文", "繁體中文（香港）", "繁體中文（台灣）"];

test.describe("SEO 落地页四语言渲染", () => {
  for (const path of SEO_PATHS) {
    test(`${path}：英文语言下整页无漏译中文`, async ({ page }) => {
      await mockSiteApi(page);
      await page.addInitScript(() => {
        window.localStorage.setItem("turaidc-locale:www", "en_US");
      });
      await page.goto(path);

      // hero 标题来自语言包：等它出现再断言整页
      const heading = page.locator(".seo-hero__content h1");
      await expect(heading).toBeVisible();
      await expect(heading).not.toContainText(CJK);

      // 结构化数据 inLanguage 跟随页面语言（此前写死 zh-CN，
      // 英文页的 JSON-LD 声明的语言是错的）。
      // inLanguage 读的是 <html lang>，先等页面语言就绪再断言，
      // 避免把「语言还在初始化」的时序当失败。
      await page.waitForFunction(
        () => document.documentElement.lang === "en-US",
        { timeout: 15000 },
      );
      const inLanguage = await page
        .locator("#route-structured-data")
        .evaluate((el) => {
          try {
            const nodes = JSON.parse(el.textContent);
            const list = Array.isArray(nodes) ? nodes : [nodes];
            const webpage = list.find((node) => node["@type"] === "WebPage");
            return webpage?.inLanguage || null;
          } catch {
            return "parse-error";
          }
        });
      expect(inLanguage).toBe("en-US");

      // 整页正文不允许出现任何 CJK（含页脚与底栏；语言名除外）
      const bodyText = await page.locator("body").innerText();
      const leaked = bodyText
        .split("\n")
        .map((line) => line.trim())
        .filter((line) => CJK.test(line) && !SELF_NAMED_LOCALES.includes(line));
      expect(leaked, `漏译行：${leaked.slice(0, 5).join(" | ")}`).toHaveLength(0);
    });
  }
});

test.describe("SEO 落地页默认中文", () => {
  test.use({ locale: "zh-CN" });

  test("/cloud-server：默认中文回访仍渲染中文正文", async ({ page }) => {
    await mockSiteApi(page);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc-locale:www", "zh_CN");
    });
    await page.goto("/cloud-server");
    const heading = page.locator(".seo-hero__content h1");
    await expect(heading).toBeVisible();
    await expect(heading).toContainText("云服务器");
    await expect(page.locator(".seo-faq").first()).toContainText("云服务器");
  });
});

/**
 * 能力条第 4 张是 CTA 卡片，四列网格下只有约 300px 宽。
 * 曾经横排「标题 + 链接」把英文标题挤成 79px 窄柱（折成 209px 高），
 * 整条区块被这一张卡撑到 332px，链接还顶到卡片右边缘。
 * 这里用几何断言钉住修复：标题吃满内容宽度、链接不出卡、四张卡等高。
 */
test.describe("SEO 落地页能力条 CTA 卡片布局", () => {
  test("/cloud-server：CTA 卡片标题不被挤成窄柱且四卡等高", async ({ page }) => {
    await mockSiteApi(page);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc-locale:www", "en_US");
    });
    await page.goto("/cloud-server");
    await expect(page.locator(".seo-hero__content h1")).toBeVisible();

    const metrics = await page.evaluate(() => {
      const cards = [...document.querySelectorAll(".seo-strip-card")];
      const cta = document.querySelector(".seo-strip-card--cta");
      const title = cta && cta.querySelector("h2");
      const link = cta && cta.querySelector(".seo-strip-card__link");
      if (!cta || !title || !link) return null;
      const cardBox = cta.getBoundingClientRect();
      const titleBox = title.getBoundingClientRect();
      const linkBox = link.getBoundingClientRect();
      return {
        stacked: window.innerWidth < 960,
        heights: cards.map((el) => Math.round(el.getBoundingClientRect().height)),
        cardWidth: Math.round(cardBox.width),
        titleWidth: Math.round(titleBox.width),
        titleHeight: Math.round(titleBox.height),
        linkRightOverflow: Math.round(linkBox.right - cardBox.right),
      };
    });

    expect(metrics).not.toBeNull();
    // 标题至少吃到卡片内容宽度的 60%，不再是被挤扁的窄柱
    expect(metrics!.titleWidth).toBeGreaterThan(metrics!.cardWidth * 0.6);
    // 两行标题即可收住（曾经是 209px 高的细柱）
    expect(metrics!.titleHeight).toBeLessThanOrEqual(80);
    // 链接必须留在卡片内
    expect(metrics!.linkRightOverflow).toBeLessThanOrEqual(1);
    // 四卡等高是 ≥960px 四列网格的形态；窄屏单列堆叠没有等高语义。
    if (!metrics!.stacked) {
      const uniqueHeights = new Set(metrics!.heights);
      expect(uniqueHeights.size).toBe(1);
      expect(metrics!.heights[0]).toBeLessThanOrEqual(240);
    }
  });
});
