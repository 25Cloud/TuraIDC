#!/usr/bin/env node
/**
 * 前端产物体积预算守卫（CI 用）。
 *
 * 为什么需要：官网战役把 locales 从 260KB 压到 114KB（-52KB gzip）、
 * 三端还做过 vendor 摇除——这种收益极易被后续「随手 import 一个大依赖」
 * 悄悄吃掉。体积预算让回归在 CI 就暴露，而不是等 Lighthouse 掉分。
 *
 * 口径：按 dist 目录内文件实际字节统计（gzip 前），阈值 = 当前基线 + 余量。
 * 超阈值时退出码 1 并打印超出的项，提示用 `--report` 更新基线前先确认是
 * 真实增长而非重复打包。
 *
 * 用法：
 *   node scripts/check-bundle-budget.mjs            # 校验
 *   node scripts/check-bundle-budget.mjs --report   # 打印当前体积（更新基线用）
 */
import { readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'

/**
 * 每端预算（KB，gzip 前总字节）。余量约 6~8%：超过基本等于「又塞了个大依赖」。
 *
 * 2026-12-05 收紧：完成首屏瘦身后重设基线——admin 848→515KB gzip 首屏、
 * console 679→445KB；这里的 total/js 是 dist 全量（含懒加载 chunk），
 * 阈值按收紧后的实测上调 6~8%。
 */
const BUDGETS = {
  'frontend-user-v3-www': { total: 3100, js: 1330 },
  // 2026-12-31 按 v0.6.0 实测更新：total=6424KB / js=3669KB。v0.5.4 之后控制台继续接入
  // 开放 API 监控、退款守卫/自动续费与多 IP 服务列表等真实功能界面，非重复打包。
  'frontend-user-v4-console': { total: 6450, js: 3700 },
  // 2026-12-16 +40KB：商品编辑页「购买约束」三键（限购/密码规则/主机名字符集）
  // 带四语言包 19 键与表单逻辑，属真实功能增量，非重复打包。
  // 2026-12-19 +45KB / js +15KB：公告与帮助正文的 Markdown 工具栏与预览。预览渲染器
  // 复用 shared/content（线上同款），走动态导入不进首屏；四语言包 12 键。
  // 2026-12-20 +40KB：个人中心按 TDesign 官方版式重排（问候条 + 左主栏 + 右账号卡）
  // 并补 Passkey 失败原因与资料页四语言包 28 键；实测 total=8356KB / js=4881KB。
  // 2026-12-31 按 v0.6.0 实测更新：total=8993KB / js=5367KB。v0.5.4 之后管理端新增开放
  // API 监控/文档/自动化、退款守卫与批量关单等真实运维页面及依赖，非重复打包。
  // 2027-01-01: 依赖批次更新（vue 3.5.48、各个官方依赖补丁/小版本等）后实测 total=9020KB、js=5383KB；
  // JS 仍在 5400KB 预算内，total 按实测微调到 9100KB（增长来自上游依赖，非新增本地代码）。
  // 2027-01-02: 管理端实例详情新增「修改商品」弹窗（ServiceProductDialog + 四语言文案），
  // 实测 total=9063KB / js=5407KB；属真实运维功能增量（本地改绑商品），js 预算上调到 5440KB。
  'frontend-admin-v3': { total: 9100, js: 5440 },
}

// 本脚本位于 shared/scripts/，仓库根在上两级（Windows 下 pathname 形如 /E:/TuraIDC/，去掉前导斜杠）
const ROOT = new URL('../../', import.meta.url).pathname.replace(/^\/([A-Za-z]:)/, '$1')

function sumDir(dir, filter) {
  let total = 0
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const p = join(dir, entry.name)
    if (entry.isDirectory()) total += sumDir(p, filter)
    else if (!filter || filter(entry.name)) total += statSync(p).size
  }
  return total
}

const report = process.argv.includes('--report')
let failed = false
for (const [app, budget] of Object.entries(BUDGETS)) {
  const dist = join(ROOT, app, 'dist')
  let total
  let js
  try {
    total = sumDir(dist)
    js = sumDir(dist, (n) => n.endsWith('.js'))
  } catch {
    console.log(`- ${app}: 无 dist，跳过（未构建）`)
    continue
  }
  const totalKb = Math.round(total / 1024)
  const jsKb = Math.round(js / 1024)
  if (report) {
    console.log(`- ${app}: total=${totalKb}KB js=${jsKb}KB（预算 ${budget.total}/${budget.js}）`)
    continue
  }
  const overTotal = totalKb > budget.total
  const overJs = jsKb > budget.js
  if (overTotal || overJs) {
    failed = true
    console.error(
      `✗ ${app}: 体积超预算 total=${totalKb}KB(限${budget.total}) js=${jsKb}KB(限${budget.js})`,
    )
  } else {
    console.log(`✓ ${app}: total=${totalKb}KB js=${jsKb}KB`)
  }
}

if (failed && !report) {
  console.error(
    '\n体积预算失败：确认增长是真实功能所需，而不是重复打包/未摇除的依赖；\n' +
      '确属需要时更新 scripts/check-bundle-budget.mjs 的 BUDGETS（并在 PR 说明原因）。',
  )
  process.exit(1)
}
