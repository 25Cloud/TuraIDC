import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));
const repositoryRoot = path.resolve(scriptDirectory, '..', '..');
const buildScript = path.join(scriptDirectory, 'build_frontends.mjs');

function run(args) {
  return spawnSync(process.execPath, [buildScript, ...args], {
    cwd: repositoryRoot,
    encoding: 'utf8',
  });
}

// 默认 dry-run：按注册表选择每个端的默认模板
{
  const result = run(['--dry-run']);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /构建 www:element/);
  assert.match(result.stdout, /构建 console:tdesign/);
  assert.match(result.stdout, /构建 admin:tdesign/);
}

// --target 逐个（旧目录名仍兼容）
for (const [target, expected] of [
  ['admin', /构建 admin:tdesign/],
  ['www', /构建 www:element/],
  ['console', /构建 console:tdesign/],
  ['frontend-admin-v3', /构建 admin:tdesign/],
]) {
  const result = run(['--dry-run', '--target', target]);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, expected);
}

// 显式选择第二套控制台模板
{
  const result = run(['--dry-run', '--target=console', '--template=arco']);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /构建 console:arco \(frontend-user-v4-console-arco, turaidc-user-v4-console-arco\)/);
  assert.doesNotMatch(result.stdout, /构建 console:tdesign/);
}

// --all-templates 构建注册表内全部模板（含 Arco），不改选择
{
  const result = run(['--dry-run', '--all-templates']);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /构建 www:element/);
  assert.match(result.stdout, /构建 console:tdesign/);
  assert.match(result.stdout, /构建 console:arco/);
  assert.match(result.stdout, /构建 admin:tdesign/);
}

// 非法 --target 报错
{
  const result = run(['--dry-run', '--target', 'unknown']);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /无法识别前端端或模板/);
}

// 管理端固定 TDesign，不能指定 Arco
{
  const result = run(['--dry-run', '--target', 'admin:arco']);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /不参与模板切换/);
}

// 不支持的参数报错（如已废弃的 --env）
{
  const result = run(['--dry-run', '--env', 'production']);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /不支持的参数/);
}

// --list-templates 展示各端与可选模板
{
  const result = run(['--list-templates']);
  assert.equal(result.status, 0, result.stderr);
  assert.match(result.stdout, /console \(用户控制台\)/);
  assert.match(result.stdout, /arco Arco Design/);
}

// --print-selection 输出机器可读选择
{
  const result = run(['--print-selection', '--target=console', '--template=arco']);
  assert.equal(result.status, 0, result.stderr);
  const selection = JSON.parse(result.stdout);
  assert.deepEqual(selection, [{
    surface: 'console',
    template: 'arco',
    dir: 'frontend-user-v4-console-arco',
    workspace: 'turaidc-user-v4-console-arco',
    ui: '@arco-design/web-vue',
  }]);
}

console.log('frontend build configuration tests passed');
