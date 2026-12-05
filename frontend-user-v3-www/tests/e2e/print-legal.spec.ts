import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

import type { Page } from "@playwright/test";
import { expect, test } from "@playwright/test";

/**
 * 官网法务文本页打印（服务条款 / 隐私政策）。
 *
 * 用户要的是「把条款打印或导成 PDF 归档」。过去打印会带出顶栏导航、语言切换、
 * 页脚四栏链接与页面按钮，正文还被卡片留白挤在中间。
 * 这里钉住：打印态隐藏站点外壳与按钮，正文可见且是 12pt，并且有显式「打印」入口。
 *
 * 打印排版本体在 shared/style/print.css；本文档页另有 scoped 打印规则处理卡片留白。
 * 设 PRINT_AUDIT_DIR 时输出 PDF/PNG 供改前改后对比，默认不写盘。
 */

const here = path.dirname(fileURLToPath(import.meta.url));

function printLabel(): string {
  const file = path.resolve(here, "../../src/locales/lang/zh_CN.json");
  const dict = JSON.parse(fs.readFileSync(file, "utf8")) as {
    common: { print: string };
  };
  return dict.common.print;
}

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
      return respond({ site_name: "测试站点", service_email: "support@example.com" });
    }

    // 法务正文：后台维护的版本（接口外层是 { sections: [...] }）
    if (pathname === "/v2/site/legal/terms" || pathname === "/v2/site/legal/privacy") {
      return respond({
        sections: [
          {
            title: "一、服务说明",
            paragraphs: ["本条用于验证打印时正文可见。", "第二条段落。"],
          },
          {
            title: "二、用户义务",
            paragraphs: ["请勿用于违法用途。"],
          },
        ],
      });
    }

    return respond({});
  });
}

async function dumpPrintArtifacts(page: Page, name: string) {
  const dir = process.env.PRINT_AUDIT_DIR;
  if (!dir) return;
  fs.mkdirSync(dir, { recursive: true });
  await page.emulateMedia({ media: "print" });
  await page.pdf({
    path: path.join(dir, `${name}.pdf`),
    format: "A4",
    printBackground: false,
  });
  await page.screenshot({
    path: path.join(dir, `${name}.png`),
    fullPage: true,
  });
  await page.emulateMedia({ media: "screen" });
}

for (const [slug, name] of [
  ["terms", "www-terms"],
  ["privacy", "www-privacy"],
] as const) {
  test(`法务页 /${slug}：有打印入口，打印态只剩条款正文`, async ({ page }) => {
    await mockSiteApi(page);
    await page.goto(`/${slug}`, { waitUntil: "domcontentloaded" });

    const card = page.locator(".legal-card");
    await expect(card).toBeVisible();
    await expect(page.getByRole("button", { name: printLabel() })).toBeVisible();

    await dumpPrintArtifacts(page, `after-${name}`);

    await page.emulateMedia({ media: "print" });

    // 站点外壳不该进纸
    await expect(page.locator(".site-header")).toBeHidden();
    await expect(page.locator(".site-footer")).toBeHidden();
    await expect(page.locator(".legal-actions")).toBeHidden();

    // 正文还在，并按 12pt 排版
    await expect(card).toBeVisible();
    await expect(card).toContainText("一、服务说明");
    const fontSize = await page
      .locator(".legal-section p")
      .first()
      .evaluate((el) => Number.parseFloat(getComputedStyle(el).fontSize));
    expect(fontSize).toBeGreaterThanOrEqual(15);
    expect(fontSize).toBeLessThanOrEqual(17);
  });
}