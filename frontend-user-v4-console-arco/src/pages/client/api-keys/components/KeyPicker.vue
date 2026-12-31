<template>
  <a-select
    v-model="keyId"
    :placeholder="$t('developer.chooseKey')"
    :aria-label="$t('developer.chooseKey')"
    allow-search
  >
    <a-option v-for="item in keys" :key="item.id" :value="item.id">
      {{ item.name || item.key_prefix }} · ••••{{ item.secret_last4 }}
      {{ item.status !== 'enabled' ? $t('apiKeys.disabledTag') : item.is_expired ? $t('developer.expired') : '' }}
    </a-option>
  </a-select>
</template>
<script setup lang="ts">
import { watch } from 'vue';

import type { ApiKeyRecord } from '@/types/client';

const props = defineProps<{ keys: ApiKeyRecord[] }>();
const keyId = defineModel<number>('keyId');
watch(
  () => props.keys,
  (list) => {
    if (list.length && !list.some((item) => item.id === keyId.value)) {
      keyId.value = (list.find((item) => item.status === 'enabled' && !item.is_expired) ?? list[0]).id;
    }
  },
  { immediate: true },
);
</script>
