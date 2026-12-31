<template>
  <a-tag :color="color" :bordered="variant === 'outline' || variant === 'light-outline'">{{ label }}</a-tag>
</template>
<script setup lang="ts">
import { getStatusConfig } from '@shared/statusConfig';
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    statusMap: Record<string, unknown>;
    status: unknown;
    variant?: 'light' | 'dark' | 'outline' | 'light-outline';
  }>(),
  { variant: 'light' },
);

const config = computed(
  () =>
    getStatusConfig(props.statusMap, props.status as string | number) as
      { label?: string; tagType?: string; color?: string } | undefined,
);
const label = computed(() => config.value?.label || String(props.status ?? '-'));
// 业务状态颜色仅在展示边界映射，状态码与文案继续来自共享真源。
const colors: Record<string, string> = {
  success: 'green',
  warning: 'orange',
  danger: 'red',
  primary: 'arcoblue',
  default: 'gray',
};
const color = computed(() => colors[String(config.value?.tagType || config.value?.color || 'default')] || 'gray');
</script>
