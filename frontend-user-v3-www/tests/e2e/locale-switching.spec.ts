import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 语言包按需加载后的切换回归（src/locales/index.ts）：
 *  - 首屏只加载初始语言 + zh_CN 兜底，其余语言切换时动态 import 注入；
 *  - 切换后整页文案必须跟着换（不能残留键名或旧语言），Element Plus 组件文案同步；
 *  - 四语言逐个往返，最后回到简体中文。
 * 语言名用自身语言显示（简体中文 / English / 繁體中文（台灣）/ 繁體中文（香港）），
 * 是切换器里唯一允许出现的跨语言 CJK 文案。
 */

const CJK = /[\u3400-\u4dbf\u4e00-\u9fff]/;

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
      return respond({ list: [] });
    }
    if (pathname === "/v2/site/product-groups") {
      return respond({ list: [] });
    }
    return respond({ list: [] });
  });
}

async function switchLanguage(page: Page, label: string) {
  await page.locator(".footer-lang__item", { hasText: label }).click();
  // 切换成功后按钮高亮立即跟随；切回当前语言是幂等操作
  await expect(page.locator(".footer-lang__item.is-active")).toHaveText(label);
}

test.describe("语言切换（按需加载语言包）", () => {
  test.use({ locale: "zh-CN" });

  test("/cloud-server：四语言逐个往返，文案始终跟随且无未译键", async ({
    page,
  }) => {
    const consoleErrors: string[] = [];
    page.on("console", (message) => {
      if (message.type() === "error") consoleErrors.push(message.text());
    });

    await mockSiteApi(page);
    await page.addInitScript(() => {
      window.localStorage.setItem("turaidc-locale:www", "zh_CN");
      window.localStorage.setItem("www_cookie_consent", "accepted");
    });
    await page.goto("/cloud-server");

    const heading = page.locator(".seo-hero__content h1");
    await expect(heading).toBeVisible();
    await expect(heading).toContainText("云服务器");

    // 简体 → 英文：整页 h1 与 <html lang> 跟随，Element Plus 组件文案由 componentsLocale 提供
    await switchLanguage(page, "English");
    await expect(heading).not.toContainText(CJK);
    await expect(page.locator("html")).toHaveAttribute("lang", "en-US");

    // 英文 → 繁體中文（台灣）
    await switchLanguage(page, "繁體中文（台灣）");
    await expect(heading).toContainText(CJK);
    await expect(page.locator("html")).toHaveAttribute("lang", "zh-TW");

    // 繁體台灣 → 繁體中文（香港）
    await switchLanguage(page, "繁體中文（香港）");
    await expect(page.locator("html")).toHaveAttribute("lang", "zh-HK");

    // 回简体：标题文案与首访一致
    await switchLanguage(page, "简体中文");
    await expect(heading).toContainText("云服务器");
    await expect(page.locator("html")).toHaveAttribute("lang", "zh-CN");

    // 页面不能出现退化的 i18n 键名（语言包缺失时的典型症状）
    const bodyText = await page.locator("body").innerText();
    expect(bodyText).not.toContain("layout.nav.");
    expect(bodyText).not.toContain("common.localeLoadFailed");

    expect(consoleErrors, consoleErrors.join(" | ")).toHaveLength(0);
  });
});

test.describe("首访语言（浏览器偏好）", () => {
  test.use({ locale: "en-US" });

  test("首访即英文：首帧语言包按需注入，无中文闪烁残留", async ({ page }) => {
    await mockSiteApi(page);
    // 不写 localStorage：由浏览器 locale 偏好决定首屏语言
    await page.goto("/cloud-server");

    const heading = page.locator(".seo-hero__content h1");
    await expect(heading).toBeVisible();
    await expect(heading).not.toContainText(CJK);
    await expect(page.locator("html")).toHaveAttribute("lang", "en-US");
    await expect(page.locator(".footer-lang__item.is-active")).toHaveText(
      "English",
    );
  });
});