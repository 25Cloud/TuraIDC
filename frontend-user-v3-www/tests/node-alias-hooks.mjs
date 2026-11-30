import { existsSync, statSync } from 'node:fs';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// 官网端 node 单测的模块解析钩子：把 Vite 的 @/ 与 @turaidc/shared/ 别名映射到真实文件，
// 让单测可以直接 import 依赖语言包（@/locales）的源码模块，不必为了「能在 node 里跑」
// 把 i18n 从数据文件里拆掉。
const appRoot = path.resolve(import.meta.dirname, '..');
const repoRoot = path.resolve(appRoot, '..');

const CANDIDATE_EXTENSIONS = ['', '.ts', '.js', '.mjs'];

function resolveFile(base) {
  for (const ext of CANDIDATE_EXTENSIONS) {
    const file = base + ext;
    if (existsSync(file) && statSync(file).isFile()) return file;
  }
  for (const ext of CANDIDATE_EXTENSIONS.slice(1)) {
    const file = path.join(base, 'index' + ext);
    if (existsSync(file) && statSync(file).isFile()) return file;
  }
  return null;
}

export async function resolve(specifier, context, nextResolve) {
  if (specifier.startsWith('@/')) {
    const file = resolveFile(path.join(appRoot, 'src', specifier.slice(2)));
    if (file) return { url: pathToFileURL(file).href, shortCircuit: true };
  }

  if (specifier.startsWith('@turaidc/shared/') || specifier.startsWith('@shared/')) {
    const relative = specifier.replace(/^@turaidc\/shared\//, '').replace(/^@shared\//, '');
    const file = resolveFile(path.join(repoRoot, 'shared', relative));
    if (file) return { url: pathToFileURL(file).href, shortCircuit: true };
  }

  return nextResolve(specifier, context);
}