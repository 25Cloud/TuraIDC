import { defineConfig } from '@playwright/test';

import base from './playwright.config';

/**
 * 窄视门口径：整套 e2e 放到 390×844（手机）下重跑一遍。
 *
 * 用途：桌面口径全绿不代表窄屏形态正确——控制台曾出现「窄屏用下拉而不是 tab」
 * 这类仅窄屏触发的分支。本配置覆盖 use.viewport，其余（webServer、preview 口径、
 * 通道变量）全部继承基配置。先跑 `pnpm run build:test` 保证产物是测试口径，
 * 再 `PW_E2E_PREVIEW=1 PW_E2E_CHANNEL=chrome pnpm run test:e2e:narrow`。
 * 注意：跑过 demo 构建（backend/scripts/build_demo.mjs）后 dist 会被演示模式覆盖，
 * 必须重建，否则 mock 不生效、结果不可信。
 */
export default defineConfig({
  ...(base as Record<string, unknown>),
  use: {
    ...((base as Record<string, unknown>).use as Record<string, unknown>),
    viewport: { width: 390, height: 844 },
  },
});
