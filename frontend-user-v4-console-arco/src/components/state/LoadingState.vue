<template>
  <div v-if="loading" class="loading-state" :class="{ 'is-compact': compact }" role="status" aria-live="polite">
    <a-spin :tip="text" />
  </div>
  <slot v-else />
</template>
<script setup lang="ts">
withDefaults(defineProps<{ loading?: boolean; text?: string; compact?: boolean }>(), {
  loading: true,
  text: '加载中',
  compact: false,
});
</script>
<style scoped>
.loading-state {
  display: grid;
  place-items: center;
  min-height: 240px;
  padding: 24px;
}
.loading-state.is-compact {
  min-height: 0;
  padding: 24px 0;
}
</style>
