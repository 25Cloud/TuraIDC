<template>
  <!--
    配置页路由切换期的壳骨架。
    为什么需要：卡片式点卡片时 `ProductsRoute` 会把 activeView 从选购页换成
    ProductDetailPage，而后者是异步 chunk。defineAsyncComponent 在 chunk 下载前
    渲染 loadingComponent——如果 loadingComponent 只有一个右侧骨架，左侧两栏目录
    会整块消失再出现，用户看到的就是「点卡片后侧栏闪白」。

    所以这里的壳与真实配置页同构：左侧同宽的两栏目录占位（216 + 244，与
    ProductCatalogNav 的 --shop-nav-rail-w / --shop-nav-catalog-w 一致），右侧是
    配置页骨架。chunk 到达后换成真实页面，外壳尺寸完全对齐，不产生跳动。
  -->
  <div
    class="pd-route-skeleton"
    role="status"
    aria-busy="true"
    :aria-label="$t('common.loading')"
  >
    <div class="pd-route-skeleton__shell">
      <div class="pd-route-skeleton__nav" aria-hidden="true">
        <div class="pd-route-skeleton__rail">
          <span
            v-for="index in 6"
            :key="`rail-${index}`"
            class="pd-route-skeleton__row"
          />
        </div>
        <div class="pd-route-skeleton__catalog">
          <span
            v-for="index in 5"
            :key="`catalog-${index}`"
            class="pd-route-skeleton__row"
          />
        </div>
      </div>
      <div class="pd-route-skeleton__main">
        <ProductConfigSkeleton mode="page" />
      </div>
    </div>
  </div>
</template>

<script setup>
import ProductConfigSkeleton from "./ProductConfigSkeleton.vue";
</script>

<style scoped lang="scss">
.pd-route-skeleton {
  min-height: calc(100vh - 160px);
  background: #f7f8fa;
  padding-bottom: 40px;
}

.pd-route-skeleton__shell {
  display: flex;
  width: 100%;
  max-width: 1280px;
  align-items: stretch;
  margin-right: auto;
  margin-left: auto;
}

/* 左侧两栏与 ProductCatalogNav 的默认宽度一致：216px + 244px */
.pd-route-skeleton__nav {
  display: flex;
  flex: 0 0 auto;
}

.pd-route-skeleton__rail,
.pd-route-skeleton__catalog {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 18px 12px;
  background: #fff;
  border-right: 1px solid var(--el-border-color-lighter, #ebeef5);
}

.pd-route-skeleton__rail {
  width: 216px;
}

.pd-route-skeleton__catalog {
  width: 244px;
}

.pd-route-skeleton__row {
  height: 14px;
  border-radius: 6px;
  background: linear-gradient(90deg, #f1f3f6 25%, #e9ecf1 37%, #f1f3f6 63%);
  background-size: 400% 100%;
  animation: pd-route-skeleton-shimmer 1.4s ease infinite;

  &:nth-child(odd) {
    width: 78%;
  }

  &:nth-child(even) {
    width: 62%;
  }
}

.pd-route-skeleton__main {
  flex: 1;
  min-width: 0;
}

@keyframes pd-route-skeleton-shimmer {
  0% {
    background-position: 100% 50%;
  }

  100% {
    background-position: 0 50%;
  }
}

@media (max-width: 900px) {
  .pd-route-skeleton__nav {
    display: none;
  }

  .pd-route-skeleton__main {
    padding: 0 12px;
  }
}
</style>
