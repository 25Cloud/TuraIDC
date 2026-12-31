/**
 * 前端模板注册表的唯一读取入口。
 *
 * 模板清单在仓库根 `frontend-templates.json`，构建、部署、校验和架构检查
 * 都从这里解析「端 → 模板 → 源码目录 / workspace 包」的映射，避免在多个脚本里
 * 重复写死模板目录名。新增模板只需登记注册表并放入对应 workspace 包。
 */
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptDirectory = path.dirname(fileURLToPath(import.meta.url));

export const defaultRepositoryRoot = path.resolve(scriptDirectory, '..', '..');
export const registryRelativePath = 'frontend-templates.json';

export function readEnvFile(filePath) {
  if (!existsSync(filePath)) {
    return {};
  }

  return readFileSync(filePath, 'utf8')
    .split(/\r?\n/)
    .reduce((env, line) => {
      const trimmed = line.trim();
      if (!trimmed || trimmed.startsWith('#')) {
        return env;
      }

      const separator = trimmed.indexOf('=');
      if (separator <= 0) {
        return env;
      }

      const key = trimmed.slice(0, separator).trim();
      const rawValue = trimmed.slice(separator + 1).trim();
      const value = rawValue.length >= 2
        && ((rawValue.startsWith('"') && rawValue.endsWith('"')) || (rawValue.startsWith("'") && rawValue.endsWith("'")))
        ? rawValue.slice(1, -1)
        : rawValue;

      env[key] = value;
      return env;
    }, {});
}

export function loadFrontendRegistry(root = defaultRepositoryRoot) {
  const registryPath = path.join(root, registryRelativePath);
  if (!existsSync(registryPath)) {
    throw new Error(`缺少前端模板注册表：${registryRelativePath}`);
  }

  let registry;
  try {
    registry = JSON.parse(readFileSync(registryPath, 'utf8'));
  } catch (error) {
    throw new Error(`前端模板注册表不是合法 JSON：${error.message}`);
  }

  if (!registry || typeof registry !== 'object' || !registry.surfaces || typeof registry.surfaces !== 'object') {
    throw new Error('前端模板注册表必须包含 surfaces 对象');
  }

  for (const [surface, config] of Object.entries(registry.surfaces)) {
    if (!config || typeof config !== 'object' || !config.templates || typeof config.templates !== 'object') {
      throw new Error(`前端模板注册表 ${surface} 缺少 templates`);
    }
    if (!config.default || !config.templates[config.default]) {
      throw new Error(`前端模板注册表 ${surface} 的 default 模板不存在`);
    }
    for (const [id, template] of Object.entries(config.templates)) {
      if (!template.dir || !template.workspace) {
        throw new Error(`前端模板注册表 ${surface}/${id} 缺少 dir 或 workspace`);
      }
    }
  }

  return registry;
}

/**
 * 根据环境变量与显式覆盖解析某个端要使用的模板。
 *
 * 优先级：显式覆盖（部署参数）> 服务端配置（backend/.env 的 selectionEnv）> 注册表默认。
 */
export function resolveTemplateSelection({ registry, env = {}, overrides = {}, targets = null }) {
  const selectedSurfaces = targets ?? Object.keys(registry.surfaces);

  return selectedSurfaces.map((surface) => {
    const surfaceConfig = registry.surfaces[surface];
    if (!surfaceConfig) {
      throw new Error(`未知前端端：${surface}（可选：${Object.keys(registry.surfaces).join(', ')}）`);
    }

    const fromEnv = surfaceConfig.selectionEnv ? env[surfaceConfig.selectionEnv] : '';
    const requested = overrides[surface] ?? (fromEnv && String(fromEnv).trim()) ?? '';
    const templateId = requested || surfaceConfig.default;

    if (surfaceConfig.switchable === false && templateId !== surfaceConfig.default) {
      throw new Error(`${surface} 不参与模板切换，只能使用默认模板 ${surfaceConfig.default}`);
    }
    if (!surfaceConfig.templates[templateId]) {
      throw new Error(
        `${surface} 不支持模板 ${templateId}；可选模板：${Object.keys(surfaceConfig.templates).join(', ')}`,
      );
    }

    return {
      surface,
      templateId,
      surfaceConfig,
      template: surfaceConfig.templates[templateId],
    };
  });
}

/** 允许用旧目录名或 workspace 包名定位端与模板，保持旧部署命令兼容。 */
export function resolvePositionalTarget(registry, token) {
  const [surfaceCandidate, templateCandidate] = token.split(/[:=]/);
  if (registry.surfaces[surfaceCandidate]) {
    return { surface: surfaceCandidate, template: templateCandidate || null };
  }

  for (const [surface, config] of Object.entries(registry.surfaces)) {
    for (const [id, template] of Object.entries(config.templates)) {
      if (template.dir === token || template.workspace === token) {
        return { surface, template: id };
      }
    }
  }

  throw new Error(`无法识别前端端或模板：${token}`);
}

/** 取 site 地址环境变量的值：进程环境优先于 backend/.env。 */
export function envValue(env, backendEnv, key) {
  return String(env[key] ?? backendEnv[key] ?? '').trim();
}

export function normalizePublicUrl(label, rawValue) {
  let url;
  try {
    url = new URL(String(rawValue || '').trim());
  } catch {
    throw new Error(`${label} 必须是 HTTP(S) 地址。`);
  }

  if (!['http:', 'https:'].includes(url.protocol)
    || !url.hostname
    || url.username
    || url.password
    || url.search
    || url.hash) {
    throw new Error(`${label} 必须是无账号信息、无查询串的 HTTP(S) 地址。`);
  }

  const trimmedPath = url.pathname.replace(/\/+$/, '');
  if (trimmedPath !== '' && !/^\/[A-Za-z0-9\-_]+(\/[A-Za-z0-9\-_]+)*$/.test(trimmedPath)) {
    throw new Error(`${label} 路径只允许字母、数字、中划线、下划线。`);
  }

  return {
    origin: url.origin,
    base: `${trimmedPath}/`,
    public: url.origin + trimmedPath,
  };
}
