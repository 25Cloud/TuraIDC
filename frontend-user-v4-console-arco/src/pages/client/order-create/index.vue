<template>
  <section class="client-order-create">
    <a-card class="order-create-card" :bordered="false">
      <div class="order-create-state">
        <a-tag color="orange">{{ $t('orderCreate.title') }}</a-tag>
        <h1>{{ $t('orderCreate.redirected') }}</h1>
        <p>{{ $t('orderCreate.description') }}</p>
        <div class="order-create-actions">
          <a-button type="primary" @click="openProducts">{{ $t('orderCreate.open') }}</a-button>
        </div>
      </div>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { openPublicProducts } from '@/utils/publicSite';

function openProducts() {
  openPublicProducts();
}
</script>
<style scoped lang="less">
.client-order-create {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: calc(100dvh - 128px);
  // padding 由 Starter 布局层统一提供
}

.order-create-card {
  width: min(100%, 42rem);
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
}

.order-create-state {
  display: flex;
  flex-direction: column;
  gap: 16px;
  align-items: center;
  padding: 32px;
  text-align: center;

  h1 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 20px;
  }

  p {
    max-width: 34rem;
    margin: 0;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 1.5;
  }
}

.order-create-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: center;
}

@media (width < @screen-sm-rem) {
  .client-order-create {
    align-items: stretch;
    min-height: auto;
  }

  .order-create-state {
    align-items: stretch;
    padding: 24px 16px;
    text-align: left;
  }

  .order-create-actions :deep(.arco-btn) {
    width: 100%;
  }
}
</style>
