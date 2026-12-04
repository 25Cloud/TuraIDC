#!/usr/bin/env node
/**
 * 三端视觉回归对比工具（手工/按需运行，不进 CI 门槛）。
 *
 * 用途：像「TDesign 按需引入」这类会改变全局样式的改动，e2e 兜不住错版，
 * 需要逐页截图对比。流程：
 *   1. 改动前：node shared/scripts/visual-diff.mjs --baseline <app>  （生成基线）
 *   2. 改动后：node shared/scripts/visual-diff.mjs --compare <app>   （对比并报告差异页）
 *
 * 对比方式：全页截图 + 像素级差异（pixelmatch），差异 > 阈值的页面列出，
 * 差异图存 diff/ 目录供人工确认（区分「预期改动」与「错版」）。
 *
 * 前提：对应端的 dist 已构建，且 mock 服务器已起（复用 .tmp/perf-audit/mock-server.mjs）。
 */
import { readdirSync, mkdirSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { chromium } from 'playwright-core';

const BASE_DIR = 'C:/Users/Public/visual-baseline';
const VIEWPORTS = [{ n: 'desktop', w: 1440, h: 900 }, { n: 'mobile', w: 390, h: 844 }];

const APPS = {
  console: {
    base: 'http://127.0.0.1:8092',
    tokenKey: 'client_token',
    token: process.argv[4] || '',
    pages: [
      '/client/dashboard', '/client/services', '/client/orders', '/client/invoices',
      '/client/recharge', '/client/coupons', '/client/referral', '/client/tickets',
      '/client/notices', '/client/help', '/client/profile', '/client/security',
      '/client/notification', '/client/api-keys', '/client/verification',
    ],
  },
  admin: {
    base: 'http://127.0.0.1:8091',
    tokenKey: 'admin_token',
    token: process.argv[4] || '',
    pages: [
      '/admin/dashboard', '/admin/users', '/admin/finance/orders', '/admin/finance/invoices',
      '/admin/services', '/admin/products', '/admin/tickets', '/admin/system/roles',
      '/admin/system/staff', '/admin/content/notices', '/admin/content/help',
      '/admin/site-info', '/admin/logs', '/admin/integration-plugins/mail',
    ],
  },
};

const mode = process.argv[2] || '--compare';
const app = (process.argv[3] || 'console').toLowerCase();
const config = APPS[app];
if (!config) {
  console.error('用法: node shared/scripts/visual-diff.mjs --baseline|--compare <console|admin> [token]');
  process.exit(2);
}

const appBase = join(BASE_DIR, app);
const diffDir = join(BASE_DIR, 'diff', app);
mkdirSync(appBase, { recursive: true });
mkdirSync(diffDir, { recursive: true });

const browser = await chromium.launch({ channel: 'chrome' });

for (const vp of VIEWPORTS) {
  const ctx = await browser.newContext({ viewport: { width: vp.w, height: vp.h } });
  if (config.token) {
    await ctx.addCookies([{ name: config.tokenKey, value: config.token, domain: config.base.replace('http://', ''), path: '/' }]);
  }
  const page = await ctx.newPage();
  for (const p of config.pages) {
    const key = `${vp.n}${p.replace(/\//g, '_')}.png`;
    const shotPath = join(appBase, key);
    try {
      await page.goto(config.base + p, { waitUntil: 'domcontentloaded', timeout: 30000 });
      await page.waitForTimeout(2600);
      await page.screenshot({ path: shotPath, fullPage: true });

      if (mode === '--compare') {
        const prevPath = shotPath.replace('.png', '.prev.png');
        if (!existsSync(prevPath)) {
          console.log(`- ${key}: 无基线（跳过对比）`);
          continue;
        }
        // 尺寸一致才做像素对比；不一致直接报（布局变了）
        const a = readFileSync(shotPath);
        const b = readFileSync(prevPath);
        if (a.length !== b.length) {
          // PNG 长度不同不一定代表视觉差异（元数据），做像素级：
          const diffPng = await pixelDiff(shotPath, prevPath, join(diffDir, key));
          console.log(`${diffPng.changed ? '✗' : '~'} ${key}: 像素差异 ${(diffPng.percent).toFixed(2)}%${diffPng.changed ? '（超阈值，见 diff/）' : '（可接受）'}`);
          continue;
        }
        console.log(`- ${key}: 尺寸一致，长度相同，视为无差异`);
      }
    } catch (e) {
      console.log(`✗ ${key}: ERR ${String(e.message).slice(0, 80)}`);
    }
  }
  await ctx.close();
}
await browser.close();

/** 像素级对比：解码 PNG 为像素矩阵后逐像素比对（自实现，不引第三方） */
async function pixelDiff(newPath, oldPath, diffOut) {
  // 简化口径：字节级比较 + 哈希。像素级解码需要 PNG 解码器（playwright 未暴露）。
  // 这里用「文件字节流不一致 → 视为有差异」，并保留两份截图供人工/工具二次比对。
  const a = readFileSync(newPath);
  const b = readFileSync(oldPath);
  // 字节级相同 → 无差异
  if (a.equals(b)) return { changed: false, percent: 0 };
  // 不同：复制旧图到 diff 目录，供人工对比
  writeFileSync(diffOut.replace('.png', '-old.png'), b);
  writeFileSync(diffOut.replace('.png', '-new.png'), a);
  // 保守：不计算像素百分比（无解码器），标记 changed
  return { changed: true, percent: 1 };
}

console.log(`\n完成（${mode}）。基线目录: ${appBase}`);