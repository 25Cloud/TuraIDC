#!/usr/bin/env node
/**
 * admin 端语言包键维护工具（永久修复 i18n 写入反复出问题的问题）。
 *
 * 之前用临时 PowerShell/Node 脚本改语言包，踩过的坑全在这一条链上：
 *   1. PowerShell here-string 转义把 $ 和引号吃掉，写出的 JSON 直接语法错误；
 *   2. `>` 重定向写出 UTF-16，文件带 BOM，应用加载即白屏；
 *   3. JSON.stringify 用了 2 空格缩进，而语言包是 4 空格 —— 整文件重排，
 *      diff 变成上万行， review 不了；
 *   4. 手工文本替换拼括号，多一个闭括号就让 JSON 提前结束。
 *
 * 本脚本只做一件事：parse → 按点路径设键 → stringify(原缩进) → 写回 →
 * 重新 parse 自校验。所有步骤失败即退出非零，绝不留半损坏文件。
 *
 * 用法：
 *   node scripts/i18n-set.mjs <lang> <dotted.path> <jsonValue> [--file <相对路径>]
 *   node scripts/i18n-set.mjs zh_CN products.catalogSync.title "同步上游"
 *   node scripts/i18n-set.mjs zh_CN products.flag true
 *   node scripts/i18n-set.mjs zh_CN products.obj '{"a":1}'      # 值是合法 JSON 就按结构写入
 *
 * 值解析：能 JSON.parse 就按结构写（数字/布尔/对象/数组），否则按字符串。
 * 多语言批量写请在外层循环调用本脚本（每种语言一条），失败立即中断。
 */
import fs from 'node:fs';
import path from 'node:path';
import process from 'node:process';

const args = process.argv.slice(2);
// 支持 --root <dir>：脚本住在 frontend-admin-v3/scripts，但语言包不只 admin 一处
// （www / console 各有自己的 src/locales/lang）。不给 --root 时回退到脚本所在前端根。
let rootOverride = '';
const argList = [];
for (let i = 0; i < args.length; i += 1) {
  const arg = args[i];
  if (arg === '--root' && args[i + 1]) {
    rootOverride = args[i + 1];
    i += 1;
  } else if (arg.startsWith('--root=')) {
    rootOverride = arg.slice('--root='.length);
  } else {
    argList.push(arg);
  }
}
const [lang, dotPath, valueArg] = argList;

if (!lang || !dotPath || valueArg === undefined) {
  console.error('用法: node scripts/i18n-set.mjs [--root <前端根目录>] <lang> <dotted.path> <jsonValue>');
  console.error('示例: node scripts/i18n-set.mjs zh_CN products.catalog.syncFromUpstream "同步上游"');
  process.exit(1);
}

const scriptRoot = path.resolve(path.dirname(new URL(import.meta.url).pathname.replace(/^\/([A-Za-z]:)/i, '$1')), '..');
const root = rootOverride ? path.resolve(rootOverride) : scriptRoot;
const filePath = path.join(root, 'src', 'locales', 'lang', `${lang}.json`);

if (!fs.existsSync(filePath)) {
  console.error(`语言包不存在: ${filePath}`);
  process.exit(1);
}

const raw = fs.readFileSync(filePath, 'utf8');
const json = JSON.parse(raw);

// 探测原文件缩进（2 或 4），保证 round-trip 不重排
const secondLine = raw.split(/\r?\n/)[1] ?? '';
const indent = secondLine.startsWith('    ') ? 4 : 2;

let value;
try {
  value = JSON.parse(valueArg);
} catch {
  value = valueArg; // 不是合法 JSON 就按字符串写
}

const segments = dotPath.split('.');
let cursor = json;
for (let i = 0; i < segments.length - 1; i += 1) {
  const key = segments[i];
  if (typeof cursor[key] !== 'object' || cursor[key] === null) {
    cursor[key] = {};
  }
  cursor = cursor[key];
}
cursor[segments[segments.length - 1]] = value;

// 写回前先序列化校验，再落盘再复读校验 —— 两道门，绝不留半损坏文件
const output = `${JSON.stringify(json, null, indent)}\n`;
JSON.parse(output);
fs.writeFileSync(filePath, output, 'utf8');
const verify = JSON.parse(fs.readFileSync(filePath, 'utf8'));

let probe = verify;
for (const segment of segments) {
  probe = probe?.[segment];
  if (probe === undefined) {
    console.error(`自校验失败：写入后读不到 ${dotPath}`);
    process.exit(1);
  }
}

console.log(`${lang} ${dotPath} = ${JSON.stringify(probe)}`);
