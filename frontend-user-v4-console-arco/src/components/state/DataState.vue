<template>
  <div class="data-state">
    <loading-state v-if="loading" :text="loadingText" compact />
    <a-empty v-else-if="empty" :description="description || emptyText" />
    <slot v-else />
  </div>
</template>
<script setup lang="ts">
import LoadingState from './LoadingState.vue';

withDefaults(
  defineProps<{
    loading?: boolean;
    empty?: boolean;
    description?: string;
    loadingText?: string;
    emptyText?: string;
  }>(),
  { description: '', loadingText: '加载中', emptyText: '暂无数据' },
);
</script>
