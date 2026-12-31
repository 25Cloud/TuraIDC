<template>
  <section class="upstream-endpoints" :aria-label="$t('apiKeys.upstream.endpointLabel')">
    <div v-for="item in endpoints" :key="item.url" class="endpoint">
      <div class="endpoint__heading">
        <strong>{{ item.system }}</strong>
        <span>{{ item.supplier }}</span>
        <a-tag v-if="item.trial" color="orange" size="small">{{ $t('apiKeys.upstream.trial') }}</a-tag>
      </div>
      <div class="endpoint__address">
        <code>{{ item.url }}</code>
        <a-button
          type="outline"
          :aria-label="$t('apiKeys.upstream.copyEndpoint', { system: item.system })"
          @click="emit('copy', item.url)"
        >
          {{ $t('apiKeys.upstream.copy') }}
        </a-button>
      </div>
      <p>{{ item.hint }}</p>
    </div>
    <p>{{ $t('apiKeys.upstream.credentialHint') }}</p>
  </section>
</template>
<script setup lang="ts">
import { computed } from 'vue';

import { t } from '@/locales';

const props = defineProps<{ endpoint: string }>();
const emit = defineEmits<{ copy: [url: string] }>();

// 按用户正在使用的系统列出地址，供应商类型由对方后台选择，不修改本地账号或既有绑定。
const endpoints = computed(() => [
  {
    system: t('apiKeys.upstream.localSystem'),
    supplier: t('apiKeys.upstream.localSupplier'),
    url: `${props.endpoint}/local`,
    hint: t('apiKeys.upstream.localHint'),
    trial: true,
  },
  {
    system: t('apiKeys.upstream.financeSystem'),
    supplier: t('apiKeys.upstream.v10Supplier'),
    url: `${props.endpoint}/v10`,
    hint: t('apiKeys.upstream.trialHint'),
    trial: true,
  },
  {
    system: t('apiKeys.upstream.businessSystem'),
    supplier: t('apiKeys.upstream.financeSupplier'),
    url: props.endpoint,
    hint: t('apiKeys.upstream.existingHint'),
    trial: false,
  },
]);
</script>
<style scoped>
.upstream-endpoints {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: 16px;
  max-width: 48rem;
  margin-bottom: 20px;
}

.endpoint__heading,
.endpoint__address {
  display: flex;
  align-items: center;
  gap: 8px;
}

.endpoint__heading {
  flex-wrap: wrap;
  color: var(--color-text-2);
}

.endpoint__heading strong {
  font-size: 14px;
  color: var(--color-text-1);
}

.endpoint__address {
  margin: 8px 0;
}

.endpoint__address code {
  flex: 1;
  min-width: 0;
  padding: 6px 12px;
  background: var(--color-fill-2);
  border-radius: var(--border-radius-small);
  color: var(--color-text-1);
  line-height: 20px;
  font-family: ui-monospace, SFMono-Regular, Consolas, monospace;
  overflow-wrap: anywhere;
  user-select: all;
}

.upstream-endpoints p {
  margin: 0;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.6;
}
</style>
