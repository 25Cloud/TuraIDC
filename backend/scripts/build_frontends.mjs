import { spawn } from 'node:child_process';
import {
  cpSync,
  existsSync,
  lstatSync,
  mkdirSync,
  readFileSync,
  readdirSync,
  renameSync,
  rmSync,
  symlinkSync,
  writeFileSync,
} from 'node:fs';
import path from 'node:path';

import {
  defaultRepositoryRoot,
  envValue,
  loadFrontendRegistry,
  normalizePublicUrl,
  readEnvFile,
  resolvePositionalTarget,
  resolveTemplateSelection,
} from './frontend_templates.mjs';

const repositoryRoot = defaultRepositoryRoot;
const backendEnvPath = path.join(repositoryRoot, 'backend', '.env');
const npmCommand = process.platform === 'win32' ? 'pnpm.cmd' : 'pnpm';

function parseArguments(argv) {
  const options = {
    dryRun: false,
    printEnv: false,
    printSelection: false,
    listTemplates: false,
    allTemplates: false,
    target: null,
    template: null,
    runtimeDir: '',
  };
  const rest = [];

  for (let index = 0; index < argv.length; index += 1) {
    const argument = argv[index];
    if (argument === '--dry-run') {
      options.dryRun = true;
      continue;
    }
    if (argument === '--print-env') {
      options.printEnv = true;
      continue;
    }
    if (argument === '--print-selection') {
      options.printSelection = true;
      continue;
    }
    if (argument === '--list-templates') {
      options.listTemplates = true;
      continue;
    }
    if (argument === '--all-templates') {
      options.allTemplates = true;
      continue;
    }
    if (argument === '--target' || argument === '--template' || argument === '--runtime-dir') {
      const value = argv[index + 1];
      if (value === undefined) {
        throw new Error(`${argument} 缺少参数值。`);
      }
      index += 1;
      if (argument === '--target') {
        options.target = value;
      } else if (argument === '--template') {
        options.template = value;
      } else {
        options.runtimeDir = value;
      }
      continue;
    }

    if (argument.startsWith('--target=')) {
      options.target = argument.slice('--target='.length);
      continue;
    }
    if (argument.startsWith('--template=')) {
      options.template = argument.slice('--template='.length);
      continue;
    }
    if (argument.startsWith('--runtime-dir=')) {
      options.runtimeDir = argument.slice('--runtime-dir='.length);
      continue;
    }
    if (argument.startsWith('--')) {
      throw new Error(`不支持的参数：${argument}`);
    }
    rest.push(argument);
  }

  if (options.template && options.allTemplates) {
    throw new Error('--all-templates 不能与 --template 同时使用。');
  }

  return { options, positional: rest };
}

function runNpm(args, env) {
  return new Promise((resolve, reject) => {
    const command = process.platform === 'win32' ? process.env.ComSpec || 'cmd.exe' : npmCommand;
    const commandArgs = process.platform === 'win32'
      ? ['/d', '/s', '/c', [npmCommand, ...args].join(' ')]
      : args;
    const child = spawn(command, commandArgs, {
      cwd: repositoryRoot,
      env,
      stdio: 'inherit',
      shell: false,
    });

    child.once('error', reject);
    child.once('exit', (code, signal) => {
      if (code === 0) {
        resolve();
        return;
      }

      reject(new Error(`前端构建失败（${signal ? `signal ${signal}` : `exit ${code ?? 'unknown'}`}）`));
    });
  });
}

function collectFiles(directory, extension) {
  if (!existsSync(directory)) {
    return [];
  }

  return readdirSync(directory, { withFileTypes: true }).flatMap((entry) => {
    const target = path.join(directory, entry.name);
    if (entry.isDirectory()) {
      return collectFiles(target, extension);
    }
    if (entry.isFile() && (!extension || target.toLowerCase().endsWith(extension))) {
      return [target];
    }
    return [];
  });
}

function verifyDist({ root, template, apiBase, ui, forbiddenUi }) {
  const distDirectory = path.join(root, template.dir, 'dist');
  const indexPath = path.join(distDirectory, 'index.html');

  if (!existsSync(indexPath)) {
    throw new Error(`${template.dir} 构建产物缺少 dist/index.html`);
  }

  const html = readFileSync(indexPath, 'utf8');
  const entryMatch = html.match(/src=["'][^"']*?assets\/js\/([^"']+\.js)["']/);
  if (!entryMatch || !existsSync(path.join(distDirectory, 'assets', 'js', entryMatch[1]))) {
    throw new Error(`${template.dir} 构建产物找不到入口 JS chunk`);
  }

  const assetDirectory = path.join(distDirectory, 'assets');
  const jsFiles = collectFiles(assetDirectory, '.js');
  const apiDomains = new Set();

  for (const filePath of jsFiles) {
    const content = readFileSync(filePath, 'utf8');
    for (const match of content.matchAll(/https?:\/\/[a-z0-9.-]+(?::\d+)?\/api/g)) {
      apiDomains.add(match[0]);
    }
  }

  const actualDomains = [...apiDomains].sort().join('\n');
  if (actualDomains !== apiBase) {
    throw new Error(
      `${template.dir} 产物 JS 里烧的 API 基址是 [${actualDomains || '无'}]，期望 [${apiBase}]`,
    );
  }

  for (const filePath of collectFiles(distDirectory).filter((file) => /\.(?:js|css|html)$/i.test(file))) {
    const content = readFileSync(filePath, 'utf8');
    if (content.includes('coyjs.cn')) {
      throw new Error(`${template.dir} 产物里出现了模板演示域名 coyjs.cn，说明某个 VITE_* 变量还是开发值`);
    }
    if (forbiddenUi && forbiddenUi.some((token) => content.includes(token))) {
      const hit = forbiddenUi.find((token) => content.includes(token));
      throw new Error(`${template.dir}（${ui}）产物里出现了不属于该模板的 UI 库标识：${hit}`);
    }
  }

  return { distDirectory, entry: `assets/js/${entryMatch[1]}`, apiBase };
}

function pathExistsLstat(target) {
  try {
    lstatSync(target);
    return true;
  } catch {
    return false;
  }
}

function publishRuntimeTemplate({ runtimeDirectory, surface, templateId, template, distDirectory, entry, apiBase }) {
  const surfaceDirectory = path.join(runtimeDirectory, surface);
  mkdirSync(surfaceDirectory, { recursive: true });

  const suffix = `${process.pid}-${Date.now()}`;
  const stagingPath = path.join(surfaceDirectory, `.${templateId}-staging-${suffix}`);
  const destinationPath = path.join(surfaceDirectory, templateId);
  const backupPath = path.join(surfaceDirectory, `.${templateId}-previous-${suffix}`);

  for (const stale of [stagingPath, backupPath]) {
    if (pathExistsLstat(stale)) {
      rmSync(stale, { recursive: true, force: true });
    }
  }

  cpSync(distDirectory, stagingPath, { recursive: true });

  const hadPrevious = pathExistsLstat(destinationPath);
  try {
    if (hadPrevious) {
      renameSync(destinationPath, backupPath);
    }
    renameSync(stagingPath, destinationPath);
  } catch (error) {
    if (pathExistsLstat(stagingPath)) {
      rmSync(stagingPath, { recursive: true, force: true });
    }
    if (hadPrevious && pathExistsLstat(backupPath) && !pathExistsLstat(destinationPath)) {
      renameSync(backupPath, destinationPath);
    }
    throw error;
  } finally {
    if (pathExistsLstat(backupPath)) {
      rmSync(backupPath, { recursive: true, force: true });
    }
  }

  const metadata = {
    version: 1,
    surface,
    template: templateId,
    label: template.label,
    ui: template.ui,
    dir: template.dir,
    workspace: template.workspace,
    entry,
    apiBase,
    source: path.relative(repositoryRoot, distDirectory).split(path.sep).join('/'),
    publishedAt: new Date().toISOString(),
  };
  const metadataPath = path.join(surfaceDirectory, `${templateId}.json`);
  const temporaryMetadataPath = `${metadataPath}.tmp-${suffix}`;
  writeFileSync(temporaryMetadataPath, `${JSON.stringify(metadata, null, 2)}\n`, 'utf8');
  renameSync(temporaryMetadataPath, metadataPath);

  return metadata;
}

/** 只把某一端的 current 软链指向已发布的模板目录；供未指定 --all-templates 的本地/单端发布使用。 */
function activateRuntimeTemplate({ runtimeDirectory, surface, templateId }) {
  const surfaceDirectory = path.join(runtimeDirectory, surface);
  const linkPath = path.join(surfaceDirectory, 'current');
  const suffix = `${process.pid}-${Date.now()}`;
  const temporaryLink = path.join(surfaceDirectory, `.current-next-${suffix}`);

  if (pathExistsLstat(temporaryLink)) {
    rmSync(temporaryLink, { recursive: true, force: true });
  }

  if (process.platform === 'win32') {
    symlinkSync(path.resolve(surfaceDirectory, templateId), temporaryLink, 'junction');
  } else {
    symlinkSync(templateId, temporaryLink, 'dir');
  }

  try {
    if (process.platform !== 'win32') {
      renameSync(temporaryLink, linkPath);
    } else {
      if (pathExistsLstat(linkPath)) {
        rmSync(linkPath, { recursive: true, force: true });
      }
      renameSync(temporaryLink, linkPath);
    }
  } finally {
    if (pathExistsLstat(temporaryLink)) {
      rmSync(temporaryLink, { recursive: true, force: true });
    }
  }
}

function describeSelection(registry, backendEnv) {
  const env = { ...backendEnv, ...process.env };
  const lines = [];

  for (const [surface, config] of Object.entries(registry.surfaces)) {
    const active = resolveTemplateSelection({
      registry,
      env,
      targets: [surface],
    })[0].templateId;
    lines.push(`${surface} (${config.label}${config.switchable === false ? '，固定' : ''})：当前 ${active}`);
    for (const [id, template] of Object.entries(config.templates)) {
      const flags = [];
      if (id === config.default) flags.push('默认');
      if (id === active) flags.push('生效');
      lines.push(`  - ${id}${flags.length ? ` [${flags.join(' / ')}]` : ''} ${template.label}（${template.ui}）→ ${template.dir} (${template.workspace})`);
    }
  }

  return lines.join('\n');
}

async function main() {
  const { options, positional } = parseArguments(process.argv.slice(2));
  const registry = loadFrontendRegistry(repositoryRoot);
  const backendEnv = readEnvFile(backendEnvPath);

  if (options.listTemplates) {
    console.log(describeSelection(registry, backendEnv));
    return;
  }

  const value = (key) => envValue(process.env, backendEnv, key);

  const apiUrl = normalizePublicUrl('APP_URL', value('APP_URL'));
  const publicUrlBySurface = {};
  for (const [surface, config] of Object.entries(registry.surfaces)) {
    publicUrlBySurface[surface] = normalizePublicUrl(`${config.urlEnv}（${surface}）`, value(config.urlEnv));
  }

  // 唯一性只约束对外前端地址；APP_URL 允许与官网同源（API 以 /api 路径区分）。
  const publicUrls = Object.values(publicUrlBySurface).map((item) => item.public);
  if (new Set(publicUrls).size !== publicUrls.length) {
    throw new Error(
      `${Object.values(registry.surfaces).map((config) => config.urlEnv).join('、')} 必须为互不相同的地址。`,
    );
  }
  if (new Set(publicUrls.map((item) => new URL(item).protocol)).size !== 1) {
    throw new Error('各对外前端地址必须使用同一协议；请统一使用 HTTP 或 HTTPS，避免浏览器混合内容。');
  }

  const baseBuildEnvironment = {
    ...process.env,
    VITE_API_BASE_URL: `${apiUrl.public}/api`,
    VITE_PUBLIC_SITE_URL: publicUrlBySurface.www?.public || '',
    VITE_CONSOLE_SITE_URL: publicUrlBySurface.console?.public || '',
    VITE_SESSION_COOKIE_DOMAIN: value('CLIENT_SESSION_COOKIE_DOMAIN'),
  };

  if (options.printEnv) {
    for (const key of [
      'VITE_API_BASE_URL',
      'VITE_PUBLIC_SITE_URL',
      'VITE_CONSOLE_SITE_URL',
      'VITE_SESSION_COOKIE_DOMAIN',
    ]) {
      console.log(`${key}=${baseBuildEnvironment[key] ?? ''}`);
    }
    return;
  }

  // 解析目标端与模板。
  const targetTokens = [
    ...(options.target ? options.target.split(',') : []),
    ...positional,
  ].map((token) => token.trim()).filter(Boolean);

  const requestedBySurface = new Map();
  let explicitSurfaces = [];

  for (const token of targetTokens) {
    const resolved = resolvePositionalTarget(registry, token);
    if (!explicitSurfaces.includes(resolved.surface)) {
      explicitSurfaces.push(resolved.surface);
    }
    if (resolved.template) {
      const previous = requestedBySurface.get(resolved.surface);
      if (previous && previous !== resolved.template) {
        throw new Error(`${resolved.surface} 同时指定了多个模板：${previous}、${resolved.template}`);
      }
      requestedBySurface.set(resolved.surface, resolved.template);
    }
  }

  if (options.template) {
    if (explicitSurfaces.length === 0) {
      throw new Error('--template 必须配合单个 --target 或端名使用，例如 --target=console --template=arco。');
    }
    if (explicitSurfaces.length !== 1) {
      throw new Error('--template 只能用于单个端；请改用 console:arco 形式的定位。');
    }
    requestedBySurface.set(explicitSurfaces[0], options.template);
  }

  const targetSurfaces = explicitSurfaces.length > 0
    ? explicitSurfaces
    : Object.keys(registry.surfaces);

  let selections;
  if (options.allTemplates) {
    if (requestedBySurface.size > 0) {
      throw new Error('--all-templates 不接受指定模板。');
    }
    selections = targetSurfaces.flatMap((surface) => {
      const config = registry.surfaces[surface];
      return Object.entries(config.templates).map(([templateId, template]) => ({
        surface,
        templateId,
        surfaceConfig: config,
        template,
      }));
    });
  } else {
    const overrides = Object.fromEntries(requestedBySurface);
    selections = resolveTemplateSelection({
      registry,
      env: { ...backendEnv, ...process.env },
      overrides,
      targets: targetSurfaces,
    });
  }

  if (options.printSelection) {
    console.log(JSON.stringify(selections.map((item) => ({
      surface: item.surface,
      template: item.templateId,
      dir: item.template.dir,
      workspace: item.template.workspace,
      ui: item.template.ui,
    })), null, 2));
    return;
  }

  if (options.dryRun) {
    console.log(`API: ${apiUrl.public}`);
    console.log(`API base: ${baseBuildEnvironment.VITE_API_BASE_URL}`);
    for (const [surface, config] of Object.entries(registry.surfaces)) {
      console.log(`${config.label}（${surface}）: ${publicUrlBySurface[surface].public} (base ${publicUrlBySurface[surface].base})`);
    }
    if (apiUrl.origin === publicUrlBySurface.www?.origin) {
      console.log(
        `注意：API 与官网同源，请确保 ${apiUrl.origin}/api 已反代到后端服务（否则前端请求会落到官网静态目录）。`,
      );
    }
    for (const item of selections) {
      const appBase = publicUrlBySurface[item.surface].base;
      console.log(`构建 ${item.surface}:${item.templateId} (${item.template.dir}, ${item.template.workspace})，base=${appBase}`);
    }
    if (options.runtimeDir) {
      console.log(`发布到运行时目录：${path.resolve(repositoryRoot, options.runtimeDir)}`);
    }
    return;
  }

  for (const item of selections) {
    const { surface, templateId, template, surfaceConfig } = item;
    const appBase = publicUrlBySurface[surface].base;
    const applicationDirectory = path.join(repositoryRoot, template.dir);
    if (!existsSync(path.join(applicationDirectory, 'package.json'))) {
      throw new Error(`模板目录不存在或缺少 package.json：${template.dir}`);
    }

    const buildEnvironment = {
      ...baseBuildEnvironment,
      ...process.env,
      VITE_API_BASE_URL: `${apiUrl.public}/api`,
      VITE_PUBLIC_SITE_URL: publicUrlBySurface.www?.public || '',
      VITE_CONSOLE_SITE_URL: publicUrlBySurface.console?.public || '',
      VITE_SESSION_COOKIE_DOMAIN: value('CLIENT_SESSION_COOKIE_DOMAIN'),
      VITE_BASE_URL: appBase,
      ...(surfaceConfig.assetEnv ? { [surfaceConfig.assetEnv]: appBase } : {}),
    };

    console.log(`构建 ${surface}:${templateId} (${template.dir})，base=${appBase} ...`);
    try {
      await runNpm(['--filter', template.workspace, 'run', 'build'], buildEnvironment);
    } catch (error) {
      console.warn(`构建 ${surface}:${templateId} 首次失败，重试一次：${error instanceof Error ? error.message : error}`);
      await runNpm(['--filter', template.workspace, 'run', 'build'], buildEnvironment);
    }

    const forbiddenUi = registry.surfaces
      ? Object.values(registry.surfaces)
          .flatMap((config) => Object.values(config.templates))
          .map((entry) => entry.ui)
          .filter((ui, index, list) => ui && ui !== template.ui && list.indexOf(ui) === index)
          .flatMap((ui) => {
            if (ui === 'tdesign-vue-next') {
              return ['tdesign-vue-next', 'tdesign-icons-vue-next'];
            }
            if (ui === 'element-plus') {
              return ['element-plus'];
            }
            return [ui];
          })
      : [];

    const verified = verifyDist({
      root: repositoryRoot,
      template,
      apiBase: `${apiUrl.public}/api`,
      ui: template.ui,
      forbiddenUi,
    });
    console.log(`  ✓ ${verified.entry} → ${verified.apiBase}`);

    if (options.runtimeDir) {
      const runtimeDirectory = path.resolve(repositoryRoot, options.runtimeDir);
      const metadata = publishRuntimeTemplate({
        runtimeDirectory,
        surface,
        templateId,
        template,
        distDirectory: verified.distDirectory,
        entry: verified.entry,
        apiBase: verified.apiBase,
      });
      console.log(`  ✓ 已发布 ${surface}/${metadata.template} 到 ${path.join(runtimeDirectory, surface, templateId)}`);
      if (!options.allTemplates) {
        activateRuntimeTemplate({ runtimeDirectory, surface, templateId });
        console.log(`  ✓ 已切换 ${surface}/current -> ${templateId}`);
      }
    }
  }

  if (!options.runtimeDir) {
    console.log('各模板保持独立 dist，未写入 backend/public。');
  } else if (options.allTemplates) {
    console.log('所有模板已独立发布到运行时目录；请执行 php artisan frontend:templates:sync 按后台配置切换 current。');
  }
}

main().catch((error) => {
  console.error(error instanceof Error ? error.message : error);
  process.exitCode = 1;
});
