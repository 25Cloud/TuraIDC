/**
 * 侧栏别名表：被收进「页内 tab 条」的旧路径 → 侧栏保留的那个入口路径。
 *
 * 背景：同页多面板收成 1 个侧栏入口后，其余面板仍保留为合法路由（书签不能 404），
 * 但它们不再有菜单项。若不做映射，直接打开 /admin/logs/api 时侧栏一项都不高亮，
 * 比收口之前更差。
 *
 * 真源只有一处：`store/modules/permission.ts` 的 ADMIN_MENU_GROUPS 里各项的 altPaths，
 * 那边建菜单时调 registerMenuAliases 注册进来。本文件不 import 任何模块，
 * 供 router/index.ts 的 getActive() 使用，避免 router ↔ store 循环引用。
 */
const menuAlias = new Map<string, string>();

export function registerMenuAliases(pairs: ReadonlyArray<{ path: string; altPaths?: readonly string[] }>) {
  menuAlias.clear();
  for (const item of pairs) {
    for (const altPath of item.altPaths || []) {
      menuAlias.set(altPath, item.path);
    }
  }
}

/** 把当前路径换算成「应该高亮的侧栏路径」；不在别名表里就原样返回。 */
export function resolveMenuActivePath(path: string): string {
  return menuAlias.get(path) || path;
}
