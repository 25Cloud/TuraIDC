#!/usr/bin/env node
// Portions Copyright © 2026 Hitmux LLC.
/**
 * 架构约束检查的自测：给每条规则造一个「必定违规」的临时样本，跑检查、断言它报错。
 *
 * 为什么必须做：一条永远通过的检查等于没有检查。这里用变异测试证明「规则真的会抓」，
 * 同时也证明「规则不会抓正常代码」（正向样本必须通过）。
 *
 * 用法：node backend/scripts/check_architecture.test.mjs
 */

import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, '../..');
const backend = path.join(root, 'backend');
const sandbox = path.join(backend, 'tests', '__arch_check_fixture__');

let failures = 0;
function assert(condition, message) {
  if (condition) {
    console.log(`  ✓ ${message}`);
  } else {
    console.log(`  ✗ ${message}`);
    failures += 1;
  }
}

/** 直接对传入目录跑规则函数：把脚本当模块用太重，这里复用 CLI + 环境变量指定扫描根目录 */
function runCheck(scanRoot) {
  try {
    const output = execFileSync('node', [path.join(scriptDir, 'check_architecture.mjs'), '--json'], {
      cwd: root,
      encoding: 'utf8',
      env: { ...process.env, ARCH_CHECK_SCAN_ROOT: scanRoot },
    });

    return JSON.parse(output);
  } catch (error) {
    // 有违规时退出码为 1，stdout 仍是 JSON
    const stdout = error.stdout?.toString() ?? '';
    try {
      return JSON.parse(stdout);
    } catch {
      return { violations: [], parseError: stdout.slice(0, 400) };
    }
  }
}

function writeFixture(relativePath, content) {
  const full = path.join(sandbox, relativePath);
  mkdirSync(path.dirname(full), { recursive: true });
  writeFileSync(full, content, 'utf8');
}

rmSync(sandbox, { recursive: true, force: true });
mkdirSync(sandbox, { recursive: true });

try {
  // -------------------------------------------------------------------------
  console.log('[1] 控制器薄层：违规样本必须被抓');

  const controllerDir = path.join(sandbox, 'app/Http/Controllers');
  mkdirSync(controllerDir, { recursive: true });
  writeFileSync(
    path.join(controllerDir, 'BadController.php'),
    `<?php
use Illuminate\\Support\\Facades\\Http;
class BadController { public function index() { return Http::get('https://x'); } }
`,
    'utf8',
  );

  const r1 = runCheck(sandbox);
  assert(
    r1.violations?.some((v) => v.rule === 'controller-thin-layer'),
    '控制器里直接用 Http::* 被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[2] 迁移只新增：up() 里 drop 必须被抓，down() 里 drop 必须放过');

  const migrationsDir = path.join(sandbox, 'database/migrations');
  mkdirSync(migrationsDir, { recursive: true });
  // 样本按真实迁移格式写成多行：单行压缩写法会造成大括号计数歧义，不代表实际代码
  writeFileSync(
    path.join(migrationsDir, '2026_01_01_000000_bad_up_drops_column.php'),
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t', function ($table) {
            $table->dropColumn('x');
        });
    }

    public function down(): void
    {
    }
};
`,
    'utf8',
  );
  writeFileSync(
    path.join(migrationsDir, '2026_01_01_000001_ok_down_only.php'),
    `<?php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('t', function ($table) {
            $table->string('x');
        });
    }

    public function down(): void
    {
        Schema::table('t', function ($table) {
            $table->dropColumn('x');
        });
    }
};
`,
    'utf8',
  );

  const r2 = runCheck(sandbox);
  const migrationHits = r2.violations?.filter((v) => v.rule === 'migration-additive-only') ?? [];
  assert(migrationHits.some((v) => v.file.includes('bad_up_drops_column')), "up() 里 dropColumn 被判定为违规");
  assert(!migrationHits.some((v) => v.file.includes('ok_down_only')), "down() 里 dropColumn 被放过（合法回滚）");

  // -------------------------------------------------------------------------
  console.log('[3] MySQL 5.7 兼容：窗口函数与 CTE 必须被抓');

  const dbDir = path.join(sandbox, 'database/sql');
  mkdirSync(dbDir, { recursive: true });
  writeFileSync(
    path.join(dbDir, 'bad_window.sql'),
    `SELECT id, ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY id) AS rn FROM orders;
`,
    'utf8',
  );
  writeFileSync(
    path.join(dbDir, 'bad_cte.sql'),
    `WITH recent AS (
  SELECT id FROM orders
)
SELECT * FROM recent;
`,
    'utf8',
  );

  const r3 = runCheck(sandbox);
  const sqlHits = r3.violations?.filter((v) => v.rule === 'mysql57-compatible') ?? [];
  assert(sqlHits.some((v) => v.file.includes('bad_window')), '窗口函数被判定为违规');
  assert(sqlHits.some((v) => v.file.includes('bad_cte')), 'CTE 被判定为违规');

  // -------------------------------------------------------------------------
  console.log('[4] Payment 不得物理删除：delete() 必须被抓');

  const servicesDir = path.join(sandbox, 'app/Services');
  mkdirSync(servicesDir, { recursive: true });
  writeFileSync(
    path.join(servicesDir, 'BadPaymentService.php'),
    `<?php
class BadPaymentService
{
    public function purge(): void
    {
        Payment::query()->find(1)->delete();
    }
}
`,
    'utf8',
  );
  // 合法：改状态
  writeFileSync(
    path.join(servicesDir, 'OkPaymentService.php'),
    `<?php
class OkPaymentService
{
    public function close(): void
    {
        Payment::query()->where('id', 1)->update(['status' => 'closed']);
    }
}
`,
    'utf8',
  );

  const rPay = runCheck(sandbox);
  const payHits = rPay.violations?.filter((v) => v.rule === 'payment-no-hard-delete') ?? [];
  assert(payHits.some((v) => v.file.includes('BadPaymentService')), 'Payment::delete() 被判定为违规');
  assert(!payHits.some((v) => v.file.includes('OkPaymentService')), 'Payment 改状态被放过');

  // -------------------------------------------------------------------------
  console.log('[5] 插件边界：app/ 下出现与插件同名的类必须被抓');

  // 先造一个插件目录，让脚本能发现这个 slug
  mkdirSync(path.join(sandbox, 'plugins/servers/zjmf_finance'), { recursive: true });
  writeFileSync(path.join(sandbox, 'plugins/servers/zjmf_finance/manifest.json'), '{}', 'utf8');
  writeFileSync(
    path.join(sandbox, 'app/Services/ZjmfFinance.php'),
    `<?php
class ZjmfFinance {}
`,
    'utf8',
  );

  const rPlugin = runCheck(sandbox);
  assert(
    rPlugin.violations?.some((v) => v.rule === 'plugin-logic-boundary'),
    '插件同名类出现在 app/ 被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[6] UI 框架一致性：admin 依赖 Element Plus 必须被抓');

  const adminDir = path.join(sandbox, 'frontend-admin-v3');
  mkdirSync(adminDir, { recursive: true });
  writeFileSync(
    path.join(adminDir, 'package.json'),
    JSON.stringify({ name: 'x', dependencies: { 'tdesign-vue-next': '^1', 'element-plus': '^2' } }),
    'utf8',
  );

  const r4 = runCheck(sandbox);
  assert(
    r4.violations?.some((v) => v.rule === 'ui-framework-consistency'),
    'admin 混用 Element Plus 被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[7] 自动生成文档标记：去掉标记必须被抓');

  const docsDir = path.join(sandbox, 'docs/develop');
  mkdirSync(docsDir, { recursive: true });
  writeFileSync(path.join(docsDir, 'database.md'), '# 数据库结构说明\n\n手写内容，没有标记。\n', 'utf8');

  const r5 = runCheck(sandbox);
  assert(
    r5.violations?.some((v) => v.rule === 'generated-doc-marker'),
    '自动生成文档缺少标记被判定为违规',
  );

  // -------------------------------------------------------------------------
  console.log('[8] 大文档提示：≥64KB 且无「不要通读」必须被抓');

  const bigDir = path.join(sandbox, 'docs/develop');
  mkdirSync(bigDir, { recursive: true });
  // 造一个刚过阈值的文件（65KB 有效内容）
  writeFileSync(
    path.join(bigDir, 'huge.md'),
    `# 巨型台账\n\n${'x'.repeat(65 * 1024)}\n`,
    'utf8',
  );
  // 同样大但带了提示：必须放过
  writeFileSync(
    path.join(bigDir, 'huge-with-notice.md'),
    `# 巨型台账\n\n> **AI 不要通读本文件**：用 grep 定位。\n\n${'x'.repeat(65 * 1024)}\n`,
    'utf8',
  );

  const r6 = runCheck(sandbox);
  const bigHits = r6.violations?.filter((v) => v.rule === 'large-doc-needs-ai-notice') ?? [];
  assert(bigHits.some((v) => v.file.includes('huge.md')), '超大文档无提示被判定为违规');
  assert(!bigHits.some((v) => v.file.includes('huge-with-notice')), '超大文档有提示被放过');

  // -------------------------------------------------------------------------
  console.log('[9] AGENTS.md 文档引用：指向不存在的路径必须被抓');

  writeFileSync(
    path.join(sandbox, 'AGENTS.md'),
    `# 入口\n\n| 任务 | 先读 |\n| --- | --- |\n| 后端 | [backend.md](docs/develop/backend.md) |\n| 不存在 | [gone.md](docs/develop/does-not-exist.md) |\n`,
    'utf8',
  );
  mkdirSync(path.join(sandbox, 'docs/develop'), { recursive: true });
  writeFileSync(path.join(sandbox, 'docs/develop/backend.md'), '# 后端\n', 'utf8');

  const r7 = runCheck(sandbox);
  const linkHits = r7.violations?.filter((v) => v.rule === 'agents-doc-link-valid') ?? [];
  assert(linkHits.some((v) => v.message.includes('does-not-exist')), '指向不存在文档的引用被判定为违规');
  assert(!linkHits.some((v) => v.message.includes('backend.md')), '指向真实存在文档的引用被放过');

  // -------------------------------------------------------------------------
  console.log('[9b] 静态安全门禁：危险函数 / 插件原始 SQL / 非恒定时间验签 / 空 HMAC 密钥 / 高置信度密钥泄露');

  writeFixture(
    'app/Services/BadSecurityService.php',
    `<?php
class BadSecurityService
{
    public function badEval(string $code): void { eval($code); }
    public function badInlineCommentEval(string $code): void { /* bypass */ EVAL($code); }
    public function badUnserialize(string $raw): mixed { return unserialize($raw); }
    public function badSignCompare(string $signature, string $expected): bool { return $signature === $expected; }
    public function badSignCompareWithComment(string $signature, string $expected): bool { return $signature === $expected; // hash_equals }
    public function badEmptyHmac(string $data): string { return hash_hmac('sha256', $data, ''); }
    public function badCommaArgEmptyHmac(array $parts): string { return hash_hmac('sha256', implode('|', $parts), '   '); }
    public function badConfigHmac(string $data): string { return hash_hmac('sha256', json_encode($data, JSON_UNESCAPED_UNICODE), trim((string) config('x.secret', ''))); }
}
`,
  );
  writeFixture(
    'app/Services/OkSecurityService.php',
    `<?php
class OkSecurityService
{
    public function okUnserialize(string $raw): mixed { return unserialize($raw, ['allowed_classes' => []]); }
    public function okSignCompare(string $signature, string $expected, string $signType): bool
    {
        if ($signType !== 'HMAC') {
            return false;
        }
        return hash_equals($expected, $signature);
    }
    public function okHmac(string $data, string $secret): string
    {
        if ($secret === '') {
            throw new RuntimeException('empty secret');
        }
        return hash_hmac('sha256', json_encode([$data, config('app.url')], JSON_UNESCAPED_UNICODE), $secret);
    }
}
`,
  );
  writeFixture(
    'plugins/gateways/bad_pay/BadPayQuery.php',
    `<?php
class BadPayQuery
{
    public function find(string $id): void { DB::table('orders')->whereRaw('id = ' . $id)->get(); }
}
`,
  );
  writeFixture(
    'plugins/gateways/ok_pay/OkPayQuery.php',
    `<?php
class OkPayQuery
{
    public function find(string $id): void { DB::table('orders')->where('id', $id)->get(); }
}
`,
  );
  const syntheticToken = ['ghp', '_', 'A1b2C3d4E5f6G7h8I9j0K1l2M3n4O5p6Q7r8'].join('');
  const syntheticPem = [
    ['-----BEGIN ', 'PRIVATE KEY-----'].join(''),
    'MIIEvQIBADANBgkqhkiG9w0BAQEFAASCBKcwggSjAgEAAoIBAQC',
    ['-----END ', 'PRIVATE KEY-----'].join(''),
  ].join('\n');
  writeFixture('config/leaked_secret.env', `GITHUB_TOKEN=${syntheticToken}\n`);
  writeFixture('config/leaked_key.pem', `${syntheticPem}\n`);
  writeFixture('config/safe.env', 'GITHUB_TOKEN=\nAPP_SECRET=your_secret_here\n');

  const rSec = runCheck(sandbox);
  const dangerHits = rSec.violations?.filter((v) => v.rule === 'security-no-dangerous-functions') ?? [];
  assert(
    dangerHits.filter((v) => v.file.includes('BadSecurityService') && /eval/i.test(v.message)).length === 2,
    'eval() 及带同行注释的大写 EVAL() 均被判定为违规',
  );
  assert(
    dangerHits.some((v) => v.file.includes('BadSecurityService') && v.message.includes('unserialize')),
    '无 allowed_classes 的 unserialize() 被判定为违规',
  );
  assert(
    !dangerHits.some((v) => v.file.includes('OkSecurityService')),
    '带 allowed_classes 白名单的 unserialize() 被放过',
  );

  const cmpHits = rSec.violations?.filter((v) => v.rule === 'security-no-non-constant-time-signature-compare') ?? [];
  assert(
    cmpHits.filter((v) => v.file.includes('BadSecurityService')).length === 2,
    '签名使用 === 裸比对（含同行注释写 hash_equals）均被判定为违规',
  );
  assert(
    !cmpHits.some((v) => v.file.includes('OkSecurityService')),
    'hash_equals() 与 signType 枚举比对被放过',
  );

  const hmacHits = rSec.violations?.filter((v) => v.rule === 'security-no-empty-hmac-secret') ?? [];
  assert(
    hmacHits.filter((v) => v.file.includes('BadSecurityService')).length === 3,
    'hash_hmac 空密钥、含逗号第 2 参数后的空白密钥与未守卫 config() 直传均被判定为违规',
  );
  assert(
    !hmacHits.some((v) => v.file.includes('OkSecurityService')),
    '第 2 参数含 config() 但第 3 参数已守卫的 hash_hmac 被放过',
  );

  const rawSqlHits = rSec.violations?.filter((v) => v.rule === 'security-no-plugin-raw-sql') ?? [];
  assert(
    rawSqlHits.some((v) => v.file.includes('BadPayQuery')),
    '插件目录原始 SQL 被判定为违规',
  );
  assert(
    !rawSqlHits.some((v) => v.file.includes('OkPayQuery')),
    '插件目录参数化查询被放过',
  );

  const secretHits = rSec.violations?.filter((v) => v.rule === 'security-no-high-confidence-secrets') ?? [];
  assert(
    secretHits.some((v) => v.file.includes('leaked_secret.env')),
    '高置信度平台 Token 字面量被判定为违规',
  );
  assert(
    secretHits.some((v) => v.file.includes('leaked_key.pem')),
    '多行 PEM 私钥块被判定为违规',
  );
  assert(
    !secretHits.some((v) => v.file.includes('safe.env')),
    '空值与占位符配置被放过',
  );
} finally {
  rmSync(sandbox, { recursive: true, force: true });
}

// -------------------------------------------------------------------------
// [10] 前端改动必须带 e2e：这条规则依赖真实 git diff，沙箱测不了。
//      做法：在真实仓库里临时改一个前端源文件，断言 --changed 模式下报错；
//      再加一个 e2e 文件，断言不再报错。结束时恢复原文件内容。
console.log('[10] 前端改动必须带 e2e：只有源码改动时必须被抓');

const probeSource = path.join(root, 'frontend-admin-v3', 'src', '__e2e_probe__.ts');
const probeSpec = path.join(root, 'frontend-admin-v3', 'tests', 'e2e', '__e2e_probe__.spec.ts');
const sourceExisted = existsSync(probeSource);
const specExisted = existsSync(probeSpec);
const originalSource = sourceExisted ? readFileSync(probeSource, 'utf8') : null;
const originalSpec = specExisted ? readFileSync(probeSpec, 'utf8') : null;

try {
  mkdirSync(path.dirname(probeSource), { recursive: true });
  mkdirSync(path.dirname(probeSpec), { recursive: true });

  // 只加源码，不加 e2e → 必须报错
  writeFileSync(probeSource, 'export const probe = 1;\n', 'utf8');
  let r8;
  try {
    const onlySource = execFileSync(
      'node',
      [path.join(scriptDir, 'check_architecture.mjs'), '--changed', '--json'],
      { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
    );
    r8 = JSON.parse(onlySource);
  } catch (error) {
    try {
      r8 = JSON.parse(error.stdout?.toString() ?? '{}');
    } catch {
      r8 = { violations: [] };
    }
  }
  assert(
    r8.violations?.some((v) => v.rule === 'frontend-change-needs-e2e'),
    '只改前端源码、不带 e2e 时判定为违规',
  );

  // 补上 e2e → 必须放过
  writeFileSync(probeSpec, "import { test } from '@playwright/test';\ntest('probe', async () => {});\n", 'utf8');
  let r9;
  try {
    const withE2e = execFileSync(
      'node',
      [path.join(scriptDir, 'check_architecture.mjs'), '--changed', '--json'],
      { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] },
    );
    r9 = JSON.parse(withE2e);
  } catch (error) {
    try {
      r9 = JSON.parse(error.stdout?.toString() ?? '{}');
    } catch {
      r9 = { violations: [] };
    }
  }
  assert(
    !r9.violations?.some((v) => v.rule === 'frontend-change-needs-e2e'),
    '补上 e2e 后放过',
  );
} finally {
  // 恢复探针文件
  if (originalSource !== null) writeFileSync(probeSource, originalSource, 'utf8');
  else rmSync(probeSource, { force: true });
  if (originalSpec !== null) writeFileSync(probeSpec, originalSpec, 'utf8');
  else rmSync(probeSpec, { force: true });
}

console.log('');
if (failures > 0) {
  console.log(`自测失败：${failures} 条断言未通过`);
  process.exit(1);
}
console.log('架构约束检查自测全部通过（规则确实会抓违规，也确实放过合法代码）。');