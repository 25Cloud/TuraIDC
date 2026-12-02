// 旧版单段商品地址（/products/{id}）规范化跳转的一次性交接缓存。
//
// 跳转会把路由记录从「旧版配置页」切到「四段商品地址」，组件树整体重挂载，
// 实例之间无法直接传 ref。这里用模块级单例把刚拉到的商品交给重挂载后的实例：
// 详情接口与库存只剩一次请求，也不会出现「骨架 → 完整页 → 骨架」的二次闪变。
//
// 列表式跳转落点是选购页（不消费这份缓存），所以加 5 秒 TTL 兜底：
// 过期后正常走网络请求，缓存不会影响之后打开的任何商品页。
const HANDOFF_TTL = 5000;

let handoff = null;

export function stashLegacyProductHandoff(id, product) {
  handoff = { id: Number(id) || 0, product, at: Date.now() };
}

/** 命中同 id 且未过期时取出并清空；否则返回 null（缓存同样清空，不留过期数据） */
export function takeLegacyProductHandoff(id) {
  const entry = handoff;
  handoff = null;

  if (!entry || entry.id !== Number(id) || !entry.product) {
    return null;
  }
  if (Date.now() - entry.at > HANDOFF_TTL) {
    return null;
  }
  return entry.product;
}
