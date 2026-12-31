import assert from 'node:assert/strict';

import {
  loadFrontendRegistry,
  normalizePublicUrl,
  resolvePositionalTarget,
  resolveTemplateSelection,
} from './frontend_templates.mjs';

const registry = loadFrontendRegistry();

// 注册表：www 仅 Element 默认并预留切换；console 有 TDesign/Arco；admin 固定不切换。
assert.deepEqual(Object.keys(registry.surfaces), ['www', 'console', 'admin']);
assert.equal(registry.surfaces.www.default, 'element');
assert.equal(registry.surfaces.console.default, 'tdesign');
assert.equal(registry.surfaces.admin.switchable, false);
assert.ok(registry.surfaces.console.templates.arco);

// 默认选择：www=element / console=tdesign / admin=tdesign
const defaults = resolveTemplateSelection({ registry, env: {} });
assert.deepEqual(defaults.map((item) => `${item.surface}:${item.templateId}`), [
  'www:element',
  'console:tdesign',
  'admin:tdesign',
]);

// 环境变量选择 console=arco
const fromEnv = resolveTemplateSelection({
  registry,
  env: { FRONTEND_TEMPLATE_CONSOLE: 'arco' },
  targets: ['console'],
});
assert.equal(fromEnv[0].templateId, 'arco');

// 显式覆盖优先于环境变量
const override = resolveTemplateSelection({
  registry,
  env: { FRONTEND_TEMPLATE_CONSOLE: 'arco' },
  overrides: { console: 'tdesign' },
  targets: ['console'],
});
assert.equal(override[0].templateId, 'tdesign');

// 管理端不允许切换到非默认模板
assert.throws(
  () => resolveTemplateSelection({ registry, env: {}, overrides: { admin: 'arco' }, targets: ['admin'] }),
  /不参与模板切换/,
);

// 未知模板明确报错并列出可选模板
assert.throws(
  () => resolveTemplateSelection({ registry, env: {}, overrides: { console: 'nope' }, targets: ['console'] }),
  /不支持模板 nope/,
);

// 旧目录名 / workspace 包名仍可定位，保持旧部署命令兼容
assert.deepEqual(resolvePositionalTarget(registry, 'frontend-admin-v3'), { surface: 'admin', template: 'tdesign' });
assert.deepEqual(resolvePositionalTarget(registry, 'turaidc-user-v4-console-arco'), {
  surface: 'console',
  template: 'arco',
});
assert.deepEqual(resolvePositionalTarget(registry, 'console:arco'), { surface: 'console', template: 'arco' });

// 子路径部署：base 带首尾斜杠，public 无尾斜杠
assert.deepEqual(normalizePublicUrl('APP_URL', 'https://example.com/console/'), {
  origin: 'https://example.com',
  base: '/console/',
  public: 'https://example.com/console',
});
assert.throws(() => normalizePublicUrl('APP_URL', 'ftp://example.com'), /必须是无账号信息、无查询串的 HTTP\(S\) 地址/);

console.log('frontend template registry tests passed');
