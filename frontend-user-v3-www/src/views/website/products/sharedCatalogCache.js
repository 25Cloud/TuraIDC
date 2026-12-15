import { getClientToken } from "@/app/runtime/session";

/**
 * 选购页与配置页共享的商品目录缓存（模块级单例）。
 *
 * 为什么需要：卡片式选购点卡片进配置页时，`ProductsRoute` 把 `ProductsPage`
 * 换成 `ProductDetailPage`，两个页面各自在内部渲染一份 `ProductCatalogNav`。
 * 此前配置页用 `<script setup>` 里的 `new Map()` 做缓存——那是**实例级**的，
 * 组件一重挂载就清空，于是每次进出配置页都重打三遍侧栏接口
 * （product-types / product-groups / children），表现为「侧栏空白一帧再填满」。
 *
 * 这里把数据放到模块作用域：跨组件实例存活，进配置页时首帧就能画出与选购页
 * 一模一样的侧栏（同一份数据、同样的选中态），请求数为 0。
 *
 * 身份隔离：登录用户与游客的分组可见性与折扣口径不同，缓存按
 * auth/guest 分区（与 api/site.js 的 catalogAuthScope 同一约定），不能串号。
 * 失效策略：进程内随页面刷新清空（模块级即会话级）；侧栏属于弱一致数据，
 * 不做额外版本号校验，分类变更刷新即生效。
 */

/**
 * 缓存分区：登录态与游客分开。
 * 注意每次读写都重新取——登录/退出后自动落到另一个分区，不需要手工清缓存。
 */
function scope() {
  return getClientToken() ? "auth" : "guest";
}

const typesByScope = new Map(); // scope -> types[]
const groupsByScope = new Map(); // `${scope}|${typeCode}` -> groups[]
const childrenByGroupId = new Map(); // `${scope}|${groupId}` -> children[]
const inflight = new Map(); // 并发去重

function key(...parts) {
  return parts.map((part) => String(part ?? "")).join("|");
}

/** 读缓存（同步，供首帧渲染使用）；没有缓存返回 null */
export function peekCatalogTypes() {
  const types = typesByScope.get(scope());

  return Array.isArray(types) && types.length ? types : null;
}

export function peekCatalogGroups(typeCode = "") {
  const groups = groupsByScope.get(key(scope(), typeCode));

  return Array.isArray(groups) && groups.length ? groups : null;
}

export function peekCatalogChildren(groupId = 0) {
  const children = childrenByGroupId.get(key(scope(), groupId));

  return Array.isArray(children) && children.length ? children : null;
}

/** 写缓存（选购页拿到聚合接口返回后写进来，配置页可直接复用） */
export function setCatalogTypes(types) {
  if (Array.isArray(types) && types.length) {
    typesByScope.set(scope(), types);
  }
}

export function setCatalogGroups(typeCode, groups) {
  if (typeCode) {
    groupsByScope.set(
      key(scope(), typeCode),
      Array.isArray(groups) ? groups : [],
    );
  }
}

export function setCatalogChildren(groupId, children) {
  if (Number(groupId) > 0) {
    childrenByGroupId.set(
      key(scope(), groupId),
      Array.isArray(children) ? children : [],
    );
  }
}

/**
 * 带并发去重的取数：同一 key 同时只发一次请求，其余调用共享同一个 Promise。
 * loader 抛错时原样抛出（调用方自己兜底成空数组），失败的 key 不落后续重试。
 */
export async function loadShared(cacheKey, loader) {
  if (inflight.has(cacheKey)) {
    return inflight.get(cacheKey);
  }

  const promise = (async () => {
    try {
      return await loader();
    } finally {
      inflight.delete(cacheKey);
    }
  })();

  inflight.set(cacheKey, promise);

  return promise;
}

/** 构造去重键（与内部缓存键同口径，供调用方使用） */
export function sharedKey(...parts) {
  return key(scope(), ...parts);
}

/** 测试与「站点配置变更」等场景可整体清空 */
export function resetSharedCatalog() {
  typesByScope.clear();
  groupsByScope.clear();
  childrenByGroupId.clear();
  inflight.clear();
}
