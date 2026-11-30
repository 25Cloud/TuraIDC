import { defineConfig, devices } from "@playwright/test";
import base from "./playwright.config";

/**
 * 窄视门口径：整套 e2e 放到 390×844（手机）下重跑一遍。
 *
 * 顶栏在 <960px 走汉堡菜单（desktop 项目只覆盖桌面断点），本配置用移动形态
 * 跑全套用例，抓「桌面全绿但窄屏形态坏」的回归。其余（webServer、preview 口径）
 * 全部继承基配置：先 `pnpm run build`，再
 * `PW_E2E_PREVIEW=1 PW_E2E_CHANNEL=chrome pnpm run test:e2e:narrow`。
 */
export default defineConfig({
  ...(base as Record<string, unknown>),
  use: {
    ...((base as Record<string, unknown>).use as Record<string, unknown>),
    viewport: { width: 390, height: 844 },
  },
  // 窄视口下并行 worker 抢 CPU，5s 默认断言超时会在与用例无关的等待上误红；
  // 放宽到 10s 只吸收调度抖动，不掩盖真实阻塞（真实阻塞仍会超时）。
  expect: { timeout: 10_000 },
  projects: [
    {
      name: "mobile",
      use: {
        ...devices["Pixel 7"],
        viewport: { width: 390, height: 844 },
      },
    },
  ],
});