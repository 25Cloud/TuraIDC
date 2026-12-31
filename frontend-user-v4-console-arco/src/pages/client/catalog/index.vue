<template>
  <section class="catalog-page">
    <a-card class="catalog-card" :bordered="false">
      <div class="catalog-result">
        <a-empty :description="$t('client.catalog.description')" />
        <p>{{ $t('client.catalog.hint') }}</p>
        <a-button type="primary" @click="openPublicProducts">{{ $t('client.catalog.openCatalog') }}</a-button>
      </div>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { onMounted } from 'vue';

import { openPublicProducts } from '@/utils/publicSite';

// 购买入口收口到官网产品页：进入本页即跳转，本页保留为兜底（跳转被拦截时展示按钮）。
onMounted(() => {
  openPublicProducts();
});
</script>
<style scoped lang="less">
.catalog-page {
  // padding 由 Starter 布局层统一提供
}

.catalog-card {
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
}

.catalog-result {
  display: flex;
  flex-direction: column;
  gap: 16px;
  align-items: center;
  padding: 32px 24px;
  text-align: center;

  p {
    margin: 0;
    color: var(--color-text-2);
    font-size: 14px;
  }
}
</style>
