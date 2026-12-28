#!/usr/bin/env node
// Portions Copyright © 2026 Hitmux LLC.
/**
 * 架构约束检查：把「写在 AGENTS.md 里靠人记」的硬规则变成程序判定。
 *
 * 设计原则：
 *   - 只检**客观可判**的项，不猜意图；误报会让人关掉检查，比没有检查更糟。
 *   - 每条规则独立、报错信息带文件与行号，能直接定位。
 *   - 全部是静态扫描，不连数据库、不启动框架，秒级完成。
 *
 * 用法：
 *   node backend/scripts/check_architecture.mjs
 *   node backend/scripts/check_architecture.mjs --changed   # 额外检查「前端改动要带 e2e」
 *   node backend/scripts/check_architecture.mjs --json
 */

import { execFileSync } from 'node:child_process';
import { existsSync, readFileSync, readdirSync, statSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const defaultRoot = path.resolve(scriptDir, '../..');

// ARCH_CHECK_SCAN_ROOT 供自测使用：扫一个临时沙箱而不是整个仓库。
// 设了它就不再依赖 git（沙箱里没有索引），改用目录遍历。
const scanRootEnv = (process.env.ARCH_CHECK_SCAN_ROOT ?? '').trim();
const sandboxMode = scanRootEnv !== '';
const root = sandboxMode ? path.resolve(scanRootEnv) : defaultRoot;
process.chdir(root);

/** 沙箱模式下的递归文件列表（相对 root，正斜杠） */
function walkFiles(dir = '.', out = []) {
  for (const entry of readdirSync(path.join(root, dir), { withFileTypes: true })) {
    if (['node_modules', 'vendor', 'dist', '.git'].includes(entry.name)) continue;
    const relative = dir === '.' ? entry.name : `${dir}/${entry.name}`;
    if (entry.isDirectory()) {
      walkFiles(relative, out);
    } else {
      out.push(relative);
    }
  }

  return out;
}

const sandboxFiles = sandboxMode ? walkFiles() : null;

const jsonOutput = process.argv.includes('--json');
const violations = [];

function report(rule, file, line, message) {
  violations.push({ rule, file, line, message });
}

function trackedFiles(pathspec = []) {
  if (sandboxMode) {
    // 沙箱根就是 backend/，规则里的 pathspec 却写的是 `backend/app/...`：
    // 去掉这个前缀才能对上，否则沙箱里所有路径都匹配不到（自测会全绿但检查无效）。
    const prefixes = pathspec.map((prefix) => prefix.replace(/^backend\//, '').replace(/\/$/, ''));

    return sandboxFiles.filter((file) =>
      prefixes.length === 0 ? true : prefixes.some((prefix) => file === prefix || file.startsWith(`${prefix}/`)),
    );
  }

  try {
    return execFileSync('git', ['-c', 'core.quotePath=false', 'ls-files', '--', ...pathspec], {
      cwd: root,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    })
      .split(/\r?\n/)
      .filter(Boolean);
  } catch {
    return [];
  }
}

function read(file) {
  return readFileSync(path.join(root, file), 'utf8');
}

function lines(file) {
  return read(file).split(/\r?\n/);
}

/**
 * 只取某个方法体内的行（用于区分 up() 与 down()）。
 * 返回 [{ line, text }]，line 是 1 基行号。
 */
function methodBody(file, methodName) {
  const all = lines(file);
  const startIndex = all.findIndex((text) => new RegExp(`function\\s+${methodName}\\s*\\(`).test(text));
  if (startIndex === -1) return [];

  const body = [];
  let depth = 0;
  let started = false;

  for (let i = startIndex; i < all.length; i += 1) {
    const text = all[i];

    // 遇到下一个方法声明且已闭合，说明当前方法体结束（防止单行写法把后一个方法吞进来）
    if (i > startIndex && started && depth <= 0 && /function\s+\w+\s*\(/.test(text)) break;

    body.push({ line: i + 1, text });

    for (const char of text) {
      if (char === '{') {
        depth += 1;
        started = true;
      } else if (char === '}') {
        depth -= 1;
      }
    }

    // 单行方法（`function up(): void { ... }`）在同一行就闭合了：
    // 直接把这一行作为完整方法体返回，不要继续吃后面的 down()。
    if (started && depth <= 0) break;
  }

  return body;
}

// ---------------------------------------------------------------------------
// 规则 1：控制器保持薄层，禁止直接 Http::* 调上游
// ---------------------------------------------------------------------------
for (const file of trackedFiles(['backend/app/Http/Controllers'])) {
  if (!file.endsWith('.php')) continue;
  lines(file).forEach((text, index) => {
    if (/^\s*use\s+Illuminate\\Support\\Facades\\Http\b/.test(text) || /\bHttp::(get|post|put|patch|delete|withHeaders|withToken)\b/.test(text)) {
      report('controller-thin-layer', file, index + 1, '控制器不得直接调用 Http::*，上游调用应进入 Service/Driver/插件');
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 2：Payment 记录不物理删除
// ---------------------------------------------------------------------------
for (const file of trackedFiles(['backend/app'])) {
  if (!file.endsWith('.php')) continue;
  lines(file).forEach((text, index) => {
    // 覆盖 Payment::query()->find(1)->delete() / where(...)->forceDelete() 等各种链式写法
    if (/Payment::[^;]*?->(delete|forceDelete)\(|->payments?\(\)->delete\(|DB::table\(['"]payments['"]\)->delete\(/.test(text)) {
      report('payment-no-hard-delete', file, index + 1, 'Payment 记录不得物理删除，只能改状态');
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 3：迁移只新增，不删表/列/索引
//
// 只看 up()：down() 里回滚 drop 是 Laravel 迁移的合法写法，不是违规。
// 例外：文件名含 drop / cleanup 的历史迁移属于既定存量，不追溯。
// ---------------------------------------------------------------------------
// 既定存量：早期就存在的结构性变更，规则明确豁免（新增迁移不得再这样写）。
// 用精确文件名而非通配，避免「未来新建一个名字里带 drop 的迁移」被自动放行。
const MIGRATION_GRANDFATHERED_FILES = new Set([
  'backend/database/migrations/2026_08_12_000001_change_schedule_task_runs_tick_foreign_to_null_on_delete.php',
  'backend/database/migrations/2026_08_20_150000_add_ticket_delivery_rule_uniqueness.php',
]);
const MIGRATION_GRANDFATHERED = /(drop_|cleanup_redundant|_drop_)/i;
for (const file of trackedFiles(['backend/database/migrations'])) {
  if (!file.endsWith('.php')) continue;
  if (MIGRATION_GRANDFATHERED_FILES.has(file)) continue;
  if (MIGRATION_GRANDFATHERED.test(path.basename(file))) continue;

  for (const { line, text } of methodBody(file, 'up')) {
    if (
      /\$table->drop(Column|Columns|Table|Index|Unique|Foreign|Primary|Morphs|Timestamps|SoftDeletes)\s*\(|Schema::drop(IfExists)?\s*\(|->drop(Column|Index|Foreign)\s*\(/.test(
        text,
      )
    ) {
      report('migration-additive-only', file, line, '迁移的 up() 只允许新增，禁止删表/删列/删索引');
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 4：SQL 兼容 MySQL 5.7，禁用 8.0 专属语法
//
// 只看真正的 SQL 语句片段：跳过注释行与 PHP 代码行，避免把 PHP 的 with() 当 CTE。
// ---------------------------------------------------------------------------
const sqlFiles = trackedFiles(['backend/database', 'backend/app']).filter(
  (file) => file.endsWith('.sql') || file.endsWith('.php'),
);
for (const file of sqlFiles) {
  const all = lines(file);
  all.forEach((text, index) => {
    const trimmed = text.trim();
    if (trimmed === '' || trimmed.startsWith('//') || trimmed.startsWith('*') || trimmed.startsWith('/*') || trimmed.startsWith('#')) {
      return;
    }
    // 窗口函数：只认 SQL 里的 OVER (PARTITION BY / ORDER BY
    if (/\bover\s*\(\s*(partition\s+by|order\s+by)/i.test(text) && !/->|::|\$/.test(text)) {
      report('mysql57-compatible', file, index + 1, '使用了窗口函数，MySQL 5.7 不支持');
    }
    // CTE：语句以 WITH 开头且形如 WITH name AS (
    if (/^\s*(with|,)\s+[a-z_][a-z0-9_]*\s+as\s*\(/i.test(text) && /select/i.test(all.slice(index, index + 6).join(' '))) {
      report('mysql57-compatible', file, index + 1, '使用了 CTE，MySQL 5.7 不支持');
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 5：插件边界——插件目录外不得出现以插件名命名的实现类
// ---------------------------------------------------------------------------
// 沙箱根就是 backend/，插件目录的相对路径随模式变化
const pluginsDir = path.join(root, sandboxMode ? 'plugins' : 'backend/plugins');
const pluginNames = existsSync(pluginsDir)
  ? readdirSync(pluginsDir, { withFileTypes: true })
      .filter((entry) => entry.isDirectory())
      .flatMap((domain) => {
        const domainPath = path.join(pluginsDir, domain.name);
        return readdirSync(domainPath, { withFileTypes: true })
          .filter((entry) => entry.isDirectory())
          .map((entry) => entry.name);
      })
  : [];

for (const file of trackedFiles(['backend/app'])) {
  if (!file.endsWith('.php')) continue;
  // 类名与 slug 都归一化掉 - 和 _，否则 zjmf_finance 永远匹配不上 ZjmfFinance
  const base = path.basename(file, '.php').replaceAll('-', '').replaceAll('_', '').toLowerCase();
  for (const slug of pluginNames) {
    const normalized = slug.replaceAll('-', '').replaceAll('_', '').toLowerCase();
    // 只报完全同名：`XxxService`/`XxxDriver` 在 app 层常是合法适配层，误报率高
    if (base === normalized) {
      report('plugin-logic-boundary', file, 1, `插件 ${slug} 的专属逻辑应放在 backend/plugins/ 内`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 6：前端不得混用 UI 框架
// ---------------------------------------------------------------------------
const UI_LIBRARIES = ['tdesign-vue-next', 'element-plus', '@arco-design/web-vue', 'ant-design-vue', 'naive-ui'];
const UI_FRAMEWORK = (() => {
  const registryPath = path.join(root, 'frontend-templates.json');
  if (existsSync(registryPath)) {
    const registry = JSON.parse(readFileSync(registryPath, 'utf8'));
    const map = {};
    for (const surface of Object.values(registry.surfaces ?? {})) {
      for (const template of Object.values(surface.templates ?? {})) {
        map[template.dir] = {
          allowed: [template.ui],
          forbidden: UI_LIBRARIES.filter((lib) => lib !== template.ui),
        };
      }
    }
    return map;
  }
  return {
    'frontend-admin-v3': { allowed: ['tdesign-vue-next'], forbidden: ['element-plus', '@arco-design/web-vue', 'ant-design-vue', 'naive-ui'] },
    'frontend-user-v4-console': { allowed: ['tdesign-vue-next'], forbidden: ['element-plus', '@arco-design/web-vue', 'ant-design-vue', 'naive-ui'] },
    'frontend-user-v3-www': { allowed: ['element-plus'], forbidden: ['tdesign-vue-next', '@arco-design/web-vue', 'ant-design-vue', 'naive-ui'] },
  };
})();

for (const [app, rule] of Object.entries(UI_FRAMEWORK)) {
  const manifestPath = path.join(root, app, 'package.json');
  if (!existsSync(manifestPath)) continue;
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8'));
  const deps = { ...(manifest.dependencies ?? {}), ...(manifest.devDependencies ?? {}) };
  for (const forbidden of rule.forbidden) {
    if (deps[forbidden]) {
      report('ui-framework-consistency', `${app}/package.json`, 1, `${app} 不应依赖 ${forbidden}（应使用 ${rule.allowed.join('/')}）`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 7：自动生成物不得手工编辑（必须带「自动生成」标记）
// ---------------------------------------------------------------------------
for (const [file, marker] of [
  ['docs/develop/database.md', '自动生成'],
  ['docs/develop/api/backend-api-catalog.md', '自动生成'],
]) {
  if (!existsSync(path.join(root, file))) continue;
  const head = read(file).slice(0, 2000);
  if (!head.includes(marker)) {
    report('generated-doc-marker', file, 1, '自动生成文档缺少「自动生成」标记，可能被手工改写');
  }
}

// ---------------------------------------------------------------------------
// 规则 8：大文档必须带「不要通读」提示
//
// 实测教训：docs/develop/database.md（291KB）与 admin-v3-migration-ledger.md（239KB）
// 都是自动生成/台账类文件，AI 若把它当普通文档通读，一次就吃掉大半个上下文窗口。
// 这条规则只对 ≥64KB 的 markdown 生效，强制它们在开头写明「怎么按需查」。
// ---------------------------------------------------------------------------
const LARGE_DOC_THRESHOLD = 64 * 1024;
const largeDocCandidates = sandboxMode
  ? sandboxFiles.filter((file) => file.startsWith('docs/') && file.endsWith('.md'))
  : trackedFiles(['docs']).filter((file) => file.endsWith('.md'));

for (const file of largeDocCandidates) {
  // 译文镜像由脚本生成，提示会随源文件复制过来，不必重复检查
  if (/^docs\/(en|zh-tw|zh-hk)\//.test(file)) continue;

  let size = 0;
  try {
    size = statSync(path.join(root, file)).size;
  } catch {
    continue;
  }
  if (size < LARGE_DOC_THRESHOLD) continue;

  const head = read(file).slice(0, 3000);
  if (!head.includes('不要通读')) {
    report(
      'large-doc-needs-ai-notice',
      file,
      1,
      `文档 ${Math.round(size / 1024)}KB 但开头没有「不要通读」提示，AI 通读会吃掉大量上下文`,
    );
  }
}

// ---------------------------------------------------------------------------
// 规则 10：AGENTS.md 里的文档引用必须真实存在
//
// AGENTS.md 是 AI 的入口文件，它指向的路径一旦失效，AI 就会「按图索骥找不到」，
// 转而猜测或跳过——比没有引用更糟。docs:check 只校验 docs/ 内部链接，管不到根文件。
// ---------------------------------------------------------------------------
if (existsSync(path.join(root, 'AGENTS.md'))) {
  const agents = read('AGENTS.md');
  const linkMatches = [...agents.matchAll(/\]\((docs\/[^)#\s]+)(?:#[^)]*)?\)/g)];

  for (const match of linkMatches) {
    const target = match[1];
    if (!existsSync(path.join(root, target))) {
      const line = agents.slice(0, match.index).split(/\r?\n/).length;
      report('agents-doc-link-valid', 'AGENTS.md', line, `引用的文档不存在：${target}`);
    }
  }
}

// ---------------------------------------------------------------------------
// 规则 11：静态安全门禁（把 docs/develop/security.md 第 8 节可机判的项固化为硬规则）
//
// 只检高置信度、零误报的静态不变量：
//   - security-no-dangerous-functions：禁用 eval/assert/system 等零基线危险函数及无白名单 unserialize
//   - security-no-plugin-raw-sql：插件目录禁止原始 SQL 入口（全仓基线为 0）
//   - security-no-non-constant-time-signature-compare：签名/HMAC 变量禁止用 ==/=== 裸比对
//   - security-no-empty-hmac-secret：禁止向 hash_hmac 传入空字面量或未经空值守卫的 config()/env()
//   - security-no-high-confidence-secrets：禁止提交高置信度云/平台 Token 或多行 PEM 私钥
// ---------------------------------------------------------------------------
function stripPhpInlineComments(line) {
  const trimmed = line.trim();
  if (
    trimmed === '' ||
    trimmed.startsWith('//') ||
    trimmed.startsWith('*') ||
    (trimmed.startsWith('#') && !trimmed.startsWith('#['))
  ) {
    return '';
  }

  // 剥离同行块注释（避免 `/* note */ eval($x);` 跳过扫描），再判断是否为空或仅余注释
  const withoutInlineBlock = trimmed.replace(/\/\*[\s\S]*?\*\//g, '').trim();
  if (withoutInlineBlock === '' || withoutInlineBlock.startsWith('/*')) {
    return '';
  }

  return withoutInlineBlock;
}

/**
 * 从给定位置（指向左括号 `(`）提取逗号分隔的顶层调用参数列表。
 * 支持嵌套括号与单双引号字符串，避免 `[^,]+` 在参数含逗号时误判。
 */
function extractCallArgs(source, openParenIndex) {
  const args = [];
  let depth = 0;
  let quote = null;
  let escaped = false;
  let current = '';

  for (let i = openParenIndex; i < source.length; i += 1) {
    const ch = source[i];

    if (quote !== null) {
      current += ch;
      if (escaped) {
        escaped = false;
      } else if (ch === '\\') {
        escaped = true;
      } else if (ch === quote) {
        quote = null;
      }
      continue;
    }

    if (ch === "'" || ch === '"') {
      quote = ch;
      if (depth > 0) current += ch;
      continue;
    }

    if (ch === '(' || ch === '[' || ch === '{') {
      if (depth > 0) current += ch;
      depth += 1;
      continue;
    }

    if (ch === ')' || ch === ']' || ch === '}') {
      depth -= 1;
      if (depth === 0) {
        args.push(current.trim());
        return args;
      }
      current += ch;
      continue;
    }

    if (ch === ',' && depth === 1) {
      args.push(current.trim());
      current = '';
      continue;
    }

    if (depth > 0) {
      current += ch;
    }
  }

  return null;
}

function isUnsafeHmacKeyExpr(keyArg) {
  if (!keyArg) return true;
  // 去掉最外层成对括号，兼容 `(config('x.secret'))` / `(string) (config('x.secret') ?? '')`
  let expr = keyArg.trim();
  while (expr.startsWith('(') && expr.endsWith(')')) {
    const inner = expr.slice(1, -1).trim();
    if (inner === '') break;
    expr = inner;
  }

  // 空串或纯空白字面量
  if (/^['"]\s*['"]$/.test(expr)) {
    return true;
  }

  // 直接传入 config()/env()（含强制转 string、trim()、?? 默认值等无空值拒绝守卫的写法）
  if (
    /^(?:\(\s*string\s*\)\s*)?(?:trim\s*\(\s*)?(?:\(\s*string\s*\)\s*)?\(?\s*(?:config|env)\s*\(/i.test(expr)
  ) {
    return true;
  }

  return false;
}

function isTestOrFixtureFile(file) {
  const normalized = file.replaceAll('\\', '/').toLowerCase();
  return (
    normalized.startsWith('backend/tests/') ||
    normalized.startsWith('tests/') ||
    normalized.includes('/tests/') ||
    normalized.includes('/fixtures/') ||
    /\.(?:spec|test)\.[cm]?[jt]sx?$/.test(path.posix.basename(normalized))
  );
}

function isStrictSignatureVar(varName) {
  const raw = varName.replace(/^\$/, '');
  if (/(?:Type|Version|Name|Method|Algo|Alg|Mode|Header|Key|Secret|Field|Source|Payload|Url|Path|Prefix|Format|Status|Error|Message|Reason|Id|No)$/i.test(raw)) {
    return false;
  }
  return /^(?:(?:expected|actual|provided|computed|calculated|received|request|raw|valid|local|remote)_?)?(?:sign|signature|hmac|digest|mac)$/i.test(raw) ||
    /(?:Sign|Signature|Hmac|Digest|Mac)$/.test(raw);
}

function isCompareCounterpartVar(varName) {
  const raw = varName.replace(/^\$/, '');
  return isStrictSignatureVar(varName) || /^(?:expected|actual|provided|computed|calculated)$/i.test(raw);
}

for (const file of trackedFiles(['backend/app', 'backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;

  const all = lines(file);
  all.forEach((text, index) => {
    const trimmed = stripPhpInlineComments(text);
    if (trimmed === '') return;

    // 仅排除函数名本身是方法声明（如 `function system(`）、类实例化（`new System(`）
    // 或对象/静态方法调用（`->system(`、`::system(`），且 PHP 函数名大小写不敏感。
    const dangerousMatch = trimmed.match(
      /(?<!->)(?<!::)(?<!function\s)(?<!new\s)\b(eval|assert|create_function|system|passthru|shell_exec|proc_open)\s*\(/i,
    );
    if (dangerousMatch) {
      report(
        'security-no-dangerous-functions',
        file,
        index + 1,
        `禁止调用危险函数 ${dangerousMatch[1]}()（见 docs/develop/security.md 第 6 节）`,
      );
    }

    if (/(?<!->)(?<!::)(?<!function\s)(?<!new\s)\bunserialize\s*\(/i.test(trimmed)) {
      const windowText = all.slice(index, index + 4).join(' ');
      if (!windowText.includes('allowed_classes')) {
        report(
          'security-no-dangerous-functions',
          file,
          index + 1,
          'unserialize() 必须显式传入 allowed_classes 白名单选项',
        );
      }
    }

    // 签名/HMAC 常量时间比对检查：两侧变量至少一侧为明确签名变量且另一侧为比对目标变量时禁止 == / ===
    for (const cmpMatch of trimmed.matchAll(/(\$[A-Za-z_][A-Za-z0-9_]*)\s*(?:===?|!==?)\s*(\$[A-Za-z_][A-Za-z0-9_]*)/g)) {
      const left = cmpMatch[1];
      const right = cmpMatch[2];
      const hit =
        (isStrictSignatureVar(left) && isCompareCounterpartVar(right)) ||
        (isStrictSignatureVar(right) && isCompareCounterpartVar(left));
      if (hit) {
        report(
          'security-no-non-constant-time-signature-compare',
          file,
          index + 1,
          `签名/HMAC 比对（${left} vs ${right}）必须使用 hash_equals()，禁止 == / ===`,
        );
      }
    }

    // hash_hmac 密钥空值 / 未守卫直传检查（使用括号平衡解析第 3 参数，避免第 2 参数含逗号漏检）
    const hmacMatch = /\bhash_hmac\s*\(/i.exec(trimmed);
    if (hmacMatch) {
      const hmacWindow = [trimmed, ...all.slice(index + 1, index + 8).map((l) => stripPhpInlineComments(l))].join(' ');
      const openIdx = hmacWindow.indexOf('(', hmacMatch.index);
      const args = openIdx >= 0 ? extractCallArgs(hmacWindow, openIdx) : null;
      if (args && args.length >= 3 && isUnsafeHmacKeyExpr(args[2])) {
        report(
          'security-no-empty-hmac-secret',
          file,
          index + 1,
          'hash_hmac() 禁止使用空密钥或未经空值守卫的 config()/env() 直传密钥',
        );
      }
    }
  });
}

// 插件目录禁止原始 SQL（docs/develop/security.md 第 5 节：全仓基线为 0）
for (const file of trackedFiles(['backend/plugins'])) {
  if (!file.endsWith('.php') || isTestOrFixtureFile(file)) continue;
  lines(file).forEach((text, index) => {
    const trimmed = stripPhpInlineComments(text);
    if (trimmed === '') return;
    if (/\bDB::(raw|statement|unprepared)\s*\(|->(whereRaw|orWhereRaw|selectRaw|havingRaw|orHavingRaw|orderByRaw|groupByRaw|fromRaw)\s*\(/i.test(trimmed)) {
      report(
        'security-no-plugin-raw-sql',
        file,
        index + 1,
        'backend/plugins/ 下禁止原始 SQL（DB::raw/statement/unprepared 与 *Raw），请使用参数化查询构造器',
      );
    }
  });
}

// 高置信度凭据与私钥块泄露检查（仅报确定性极高的平台 Token 前缀与真实多行 PEM 私钥）
const SECRET_SCAN_EXTENSIONS = new Set([
  '.php', '.js', '.mjs', '.cjs', '.ts', '.tsx', '.vue', '.json', '.yml', '.yaml',
  '.env', '.ini', '.conf', '.sh', '.bash', '.sql', '.md', '.txt', '.pem', '.key',
]);
const HIGH_CONFIDENCE_SECRET_PATTERNS = [
  ['AWS Access Key', /\b(?:AKIA|ASIA)[A-Z0-9]{16}\b/],
  ['GitHub Token', /\bgh[pousr]_[A-Za-z0-9]{30,255}\b/],
  ['GitLab Token', /\bglpat-[A-Za-z0-9_-]{20,255}\b/],
  ['Slack Token', /\bxox[baprs]-[A-Za-z0-9-]{20,255}\b/],
  ['Stripe Live Key', /\bsk_live_[A-Za-z0-9]{20,255}\b/],
  ['Google API Key', /\bAIza[0-9A-Za-z_-]{30,255}\b/],
];
const REAL_PEM_PRIVATE_KEY_PATTERN =
  /-----BEGIN (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----\r?\n[A-Za-z0-9+/=]{24,}[\s\S]{0,8192}?-----END (?:RSA |EC |DSA |OPENSSH |PGP )?PRIVATE KEY-----/;

for (const file of trackedFiles([])) {
  if (isTestOrFixtureFile(file)) continue;
  const normalized = file.replaceAll('\\', '/');
  const base = path.posix.basename(normalized).toLowerCase();
  if (base === 'pnpm-lock.yaml' || base === 'composer.lock' || base === 'package-lock.json') continue;
  if (normalized === 'backend/scripts/sensitive_file_scan.mjs' || normalized === 'scripts/sensitive_file_scan.mjs') continue;

  const ext = path.posix.extname(base);
  if (!SECRET_SCAN_EXTENSIONS.has(ext) && !base.startsWith('.env')) continue;

  let content;
  try {
    const stat = statSync(path.join(root, file));
    if (!stat.isFile() || stat.size > 2 * 1024 * 1024) continue;
    content = read(file);
  } catch {
    continue;
  }

  const pemMatch = REAL_PEM_PRIVATE_KEY_PATTERN.exec(content);
  if (pemMatch) {
    const line = content.slice(0, pemMatch.index).split(/\r?\n/).length;
    report('security-no-high-confidence-secrets', file, line, '检测到疑似真实 PEM 私钥内容，禁止将私钥提交到仓库');
  }

  content.split(/\r?\n/).forEach((text, index) => {
    for (const [label, pattern] of HIGH_CONFIDENCE_SECRET_PATTERNS) {
      if (pattern.test(text)) {
        report('security-no-high-confidence-secrets', file, index + 1, `检测到疑似硬编码凭据（${label}），禁止提交到仓库`);
      }
    }
  });
}

// ---------------------------------------------------------------------------
// 规则 9：前端改动必须带 e2e 改动（仅 --changed 模式）
// ---------------------------------------------------------------------------
if (process.argv.includes('--changed')) {
  let changed = [];
  try {
    changed = execFileSync('git', ['diff', '--name-only', 'HEAD'], { cwd: root, encoding: 'utf8' })
      .split(/\r?\n/)
      .filter(Boolean)
      .map((file) => file.replaceAll('\\', '/'));
    changed = changed.concat(
      execFileSync('git', ['ls-files', '--others', '--exclude-standard'], { cwd: root, encoding: 'utf8' })
        .split(/\r?\n/)
        .filter(Boolean)
        .map((file) => file.replaceAll('\\', '/')),
    );
  } catch {
    changed = [];
  }

  const frontendSource = changed.filter(
    (file) =>
      /\.(vue|ts|tsx|js)$/.test(file) && Object.keys(UI_FRAMEWORK).some((dir) => file.startsWith(dir + '/src/')),
  );
  // 每个被改动的前端端各自都要带 e2e，不能拿别的端的 e2e 文件充数。
  const changedApps = Object.keys(UI_FRAMEWORK).filter((dir) =>
    frontendSource.some((file) => file.startsWith(dir + '/src/')),
  );
  const appsWithoutE2e = changedApps.filter(
    (dir) => !changed.some((file) => file.startsWith(dir + '/tests/e2e/') && /\.(spec|test)\.(ts|js)$/.test(file)),
  );

  if (appsWithoutE2e.length > 0) {
    const firstSource = frontendSource.find((file) => file.startsWith(appsWithoutE2e[0] + '/src/')) ?? frontendSource[0];
    report(
      'frontend-change-needs-e2e',
      firstSource,
      1,
      `改动了 ${frontendSource.length} 个前端源文件，但 ${appsWithoutE2e.join('、')} 没有任何 e2e 改动`,
    );
  }
}

// ---------------------------------------------------------------------------

if (jsonOutput) {
  console.log(JSON.stringify({ violations }, null, 2));
} else if (violations.length === 0) {
  console.log('架构约束检查通过。');
} else {
  console.log(`架构约束检查失败（${violations.length} 项）：`);
  for (const item of violations) {
    console.log(`  - [${item.rule}] ${item.file}:${item.line} ${item.message}`);
  }
}

process.exit(violations.length === 0 ? 0 : 1);
