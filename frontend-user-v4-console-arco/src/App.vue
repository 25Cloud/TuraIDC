<template>
  <a-config-provider :locale="getComponentsLocale">
    <router-view :key="locale" :class="[mode]" />
  </a-config-provider>
</template>
<script setup lang="ts">
import { computed } from 'vue';

import { useLocale } from '@/locales/useLocale';
import { useSettingStore } from '@/store';

const store = useSettingStore();

const mode = computed(() => {
  return store.displayMode;
});

const { getComponentsLocale, locale } = useLocale();
</script>
<style lang="less" scoped>
#nprogress .bar {
  background: rgb(var(--primary-6)) !important;
}
</style>
