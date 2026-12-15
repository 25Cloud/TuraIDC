/**
 * 配置页 chunk 预取。
 *
 * 卡片式选购点卡片时才首次下载 `ProductDetail`（约 52KB，gzip 后 ~15KB）：
 * 下载期间右侧是空白，这就是「点卡片后闪白」的一部分来源。卡片悬停/聚焦时
 * 提前拉一次，真正点击时模块已在内存，切换立即完成。
 *
 * 模块图自身会缓存已解析的模块，重复调用不会重复请求；失败静默忽略
 * （真正点击时 defineAsyncComponent 还会再按需加载并显示骨架）。
 */
let preloadPromise = null;

export function preloadProductDetail() {
  if (!preloadPromise) {
    preloadPromise = import("../ProductDetail/index.vue").catch(() => null);
  }

  return preloadPromise;
}
