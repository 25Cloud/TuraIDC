/**
 * 校验前端 dist 的构建环境：把「用错地址构建出的产物」在上传前拦住。
 *
 * 实盘事故：本地 `pnpm run build` 直接构建，产物里 API 指向 127.0.0.1、
 * cookieDomain 为空，上传后表现为「登录成功却提示过期」「dash 首页没有登录态」。
 * 根因是构建脚本的真源是 backend/.env，而单独跑 vite build 会绕过它。
 *
 * 用法：
 *   node backend/scripts/check_frontend_dist.mjs                # 校验三端产物
 *   node backend/scripts/check_frontend_dist.mjs --expect api.25y.cn
 */
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

import { loadFrontendRegistry } from './frontend_templates.mjs';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, '..', '..');

const expectArg = (process.argv.find((a) => a.startsWith('--expect=')) ?? '').slice('--expect='.length);
const expectedHost = expectArg.trim();

const registry = loadFrontendRegistry(root);
const APPS = Object.entries(registry.surfaces).flatMap(([surface, config]) =>
  Object.values(config.templates).map((template) => ({
    dir: template.dir,
    needsCookieDomain: surface !== 'admin',
  })),
);

const problems = [];

for (const app of APPS) {
  const jsDir = path.join(root, app.dir, 'dist', 'assets', 'js');
  if (!existsSync(jsDir)) {
    problems.push(`${app.dir}: 没有 dist/assets/js，先构建`);
    continue;
  }

  let apiHosts = new Set();
  let cookieDomain = '';
  let localhostLeak = false;

  for (const name of readdirSync(jsDir).filter((f) => f.endsWith('.js'))) {
    const code = readFileSync(path.join(jsDir, name), 'utf8');

    // 只收集「我们自己的」API 源站：第三方服务（api.geetest.com 等）不算，
    // 否则会误判成构建地址错误。
    for (const m of code.matchAll(/https?:\/\/api\.[a-z0-9.-]+/gi)) {
      if (!/geetest|google|github|aliyun|tencent/i.test(m[0])) apiHosts.add(m[0]);
    }

    const domainMatch = code.match(/cookieDomain:\s*"([^"]*)"/);
    if (domainMatch && !cookieDomain) cookieDomain = domainMatch[1];

    if (/https?:\/\/(127\.0\.0\.1|localhost)[:/]/.test(code)) localhostLeak = true;
  }

  const apiHost = [...apiHosts][0] ?? '';
  if (!apiHost) {
    problems.push(`${app.dir}: 产物里找不到 API 源站，构建可能不完整`);
  }

  if (localhostLeak) {
    problems.push(`${app.dir}: 产物里含 127.0.0.1 / localhost，不能用本地环境构建后上传（走 pnpm run build:frontends）`);
  }

  if (expectedHost && apiHost && !apiHost.includes(expectedHost)) {
    problems.push(`${app.dir}: API 域名是 ${apiHost}，期望包含 ${expectedHost}`);
  }

  if (app.needsCookieDomain && !cookieDomain) {
    problems.push(`${app.dir}: cookieDomain 为空，跨子域登录态会失效（需 CLIENT_SESSION_COOKIE_DOMAIN）`);
  }

  console.log(`${app.dir.padEnd(28)} api=${apiHost || '(none)'}  cookieDomain=${cookieDomain || '(none)'}`);
}

if (problems.length > 0) {
  console.log('\n前端产物校验失败：');
  for (const p of problems) console.log(`  - ${p}`);
  process.exit(1);
}

console.log('\n前端产物校验通过。');
