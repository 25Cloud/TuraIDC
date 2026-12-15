<template>
  <component :is="activeView" />
</template>

<script setup>
import { computed, defineAsyncComponent } from "vue";
import { useRoute } from "vue-router";

import ProductConfigSkeleton from "./ProductConfigSkeleton.vue";
import ProductDetailRouteSkeleton from "./ProductDetailRouteSkeleton.vue";

import {
  DISPLAY_MODE_CARD,
  useProductDisplayMode,
} from "./useProductDisplayMode";

/**
 * 选购页路由入口：URL 只描述「看哪里」，展示方式只描述「怎么渲染」。
 *
 * 两种形态共用同一套地址：
 *   /products/:typeSlug
 *   /products/:typeSlug/:groupId
 *   /products/:typeSlug/:groupId/:childGroupId
 *   /products/:typeSlug/:groupId/:childGroupId/:productId
 *
 * - 目录地址（1-3 段）：两种形态都由选购页渲染；列表式会自动补全到商品段，
 *   卡片式展示商品卡片网格；
 * - 商品地址（4 段）：列表式在选购页内联配置，卡片式渲染独立配置页——
 *   地址相同，只是渲染方式不同，这样两种形态的用户可以互相分享链接。
 *
 * 卡片 → 配置页的切换发生在下面 activeView 的内核替换上（不是路由级过渡），
 * 所以两个异步组件必须自带 loadingComponent：此前只传 loader，chunk 下载期间
 * defineAsyncComponent 渲染的是空注释节点，用户看到的就是右侧整块闪白。
 * 预取见 productDetailPreload.js（卡片悬停/聚焦时提前拉 chunk）。
 */
const ProductsPage = defineAsyncComponent({
  loader: () => import("./index.vue"),
  loadingComponent: ProductConfigSkeleton,
  delay: 0,
});

const ProductDetailPage = defineAsyncComponent({
  loader: () => import("../ProductDetail/index.vue"),
  // chunk 下载期必须用「含左侧两栏目录占位」的壳骨架：只给右侧骨架会让侧栏
  // 整块消失再出现（点卡片后闪白）。壳的列宽与 ProductCatalogNav 完全一致。
  loadingComponent: ProductDetailRouteSkeleton,
  delay: 0,
});

const route = useRoute();
const { displayMode } = useProductDisplayMode();

const activeView = computed(() => {
  const hasProduct = Number(route.params?.productId || 0) > 0;

  return displayMode.value === DISPLAY_MODE_CARD && hasProduct
    ? ProductDetailPage
    : ProductsPage;
});
</script>
