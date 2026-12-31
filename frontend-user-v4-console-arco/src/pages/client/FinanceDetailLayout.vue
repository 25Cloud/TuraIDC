<template>
  <section class="finance-detail">
    <header class="client-page-heading">
      <div class="detail-title">
        <router-link class="detail-back" :to="backTo" :aria-label="backLabel" :title="backLabel">
          <icon-arrow-left />
        </router-link>
        <h1>{{ title }}</h1>
        <slot name="status" />
      </div>
      <div v-if="number" class="detail-number">
        <span>{{ numberLabel }}</span>
        <span>{{ number }}</span>
        <button
          type="button"
          :aria-label="$t('serviceConsole.copyLabel', { label: numberLabel })"
          :title="$t('serviceConsole.copyLabel', { label: numberLabel })"
          @click="
            copyText(number, { successMsg: $t('common.copiedToClipboard'), errorMsg: $t('common.copyFailedManual') })
          "
        >
          <service-icon name="file-copy" />
        </button>
      </div>
      <div class="detail-actions">
        <slot name="actions" />
        <a-button
          :title="refreshLabel"
          :aria-label="refreshLabel"
          :disabled="busy"
          :loading="loading"
          @click="$emit('refresh')"
        >
          <template #icon><service-icon name="refresh" /></template>
        </a-button>
      </div>
    </header>

    <loading-state v-if="loading && !ready" :text="loadingText" />
    <a-spin v-else-if="ready" class="detail-body" :loading="loading" :tip="loadingText">
      <slot />
    </a-spin>
    <div v-else class="detail-empty" role="alert">
      <a-empty :description="failureText" />
      <a-button @click="$emit('refresh')">{{ $t('serviceConsole.panelState.retry') }}</a-button>
    </div>
  </section>
</template>
<script setup lang="ts">
import { IconArrowLeft } from '@arco-design/web-vue/es/icon';

import LoadingState from '@/components/state/LoadingState.vue';
import { copyText } from '@/utils/format';

import ServiceIcon from './services/ServiceIcon.vue';

defineProps<{
  title: string;
  backTo: string;
  backLabel: string;
  number?: string;
  numberLabel: string;
  refreshLabel: string;
  loadingText: string;
  failureText: string;
  loading: boolean;
  ready: boolean;
  busy?: boolean;
}>();
defineEmits<{ refresh: [] }>();
</script>
<style scoped lang="less">
.finance-detail {
  min-width: 0;
  overflow-wrap: anywhere;
  color: var(--color-text-1);
  font: var(--fs-body-size) / var(--fs-body-line) var(--fs-font-family);
}

.client-page-heading {
  gap: 4px 20px;
  padding-block: 5px;
}
.detail-title,
.detail-number,
.detail-actions {
  display: flex;
  align-items: center;
  min-width: 0;
  gap: 10px;
}

.detail-title {
  flex-wrap: wrap;
}
.detail-number {
  flex: 1 1 240px;
  gap: 6px;
  color: var(--color-text-1);
  font-variant-numeric: tabular-nums;

  > span:first-child {
    color: var(--color-text-2);
  }
}

.detail-back,
.detail-number button {
  display: grid;
  place-items: center;
  flex: none;
  width: var(--fs-control-height);
  height: var(--fs-control-height);
  border: none;
  background: transparent;
  color: var(--color-text-2);
  cursor: pointer;
  font-size: 16px;

  &:hover {
    color: rgb(var(--primary-6));
    background: var(--color-fill-1);
  }
  &:focus-visible {
    outline: 2px solid rgb(var(--primary-6));
    outline-offset: -2px;
  }
}

.detail-back {
  margin-inline-start: -8px;
}
.detail-actions {
  margin-inline-start: auto;
  flex-wrap: wrap;
  justify-content: flex-end;
}
.detail-body {
  display: block;
  width: 100%;
  min-width: 0;
}
.detail-empty {
  margin-top: var(--fs-content-inset);
  display: grid;
  justify-items: center;
  gap: 12px;
  padding: 48px 12px;
  background: var(--color-bg-2);
}

@media (width < 768px) {
  .client-page-heading {
    gap: 0 8px;
  }
  .detail-back {
    margin-inline-start: -12px;
  }
  .detail-number {
    flex-basis: 100%;
  }
  .detail-number > span:first-child {
    flex-shrink: 0;
    max-width: 34%;
  }
  .detail-actions {
    gap: 8px;
    margin: 0 0 4px;
    justify-content: flex-start;
  }
  .detail-actions :deep(.arco-btn) {
    max-width: 100%;
    height: auto;
    white-space: normal;
  }
}
</style>
