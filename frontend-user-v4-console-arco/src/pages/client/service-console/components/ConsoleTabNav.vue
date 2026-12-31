<template>
  <div
    v-if="items.length"
    ref="tablist"
    class="console-tab-nav"
    role="tablist"
    :aria-label="$t('serviceConsole.sections')"
    @keydown="navigateTabs"
  >
    <button
      v-for="item in items"
      :id="`instance-tab-${item.key}`"
      :key="item.key"
      type="button"
      class="console-tab-item"
      :class="{ 'is-active': activeTab === item.key }"
      role="tab"
      aria-controls="instance-tab-panel"
      :aria-selected="activeTab === item.key"
      :tabindex="activeTab === item.key ? 0 : -1"
      @click="activate(item.key)"
    >
      <span>{{ item.label }}</span>
    </button>
  </div>
</template>
<script setup lang="ts">
import { nextTick, ref, watch } from 'vue';

import type { ServiceConsoleNavItem } from './registry';

const props = defineProps<{
  items: ServiceConsoleNavItem[];
  activeTab: string;
}>();

const emit = defineEmits<{
  'update:activeTab': [value: string];
}>();

const tablist = ref<HTMLElement | null>(null);

function activate(key: string) {
  if (key !== props.activeTab) emit('update:activeTab', key);
}

async function navigateTabs(event: KeyboardEvent) {
  const current = props.items.findIndex((item) => item.key === props.activeTab);
  const count = props.items.length;
  if (!count || current < 0) return;
  let target: number;
  switch (event.key) {
    case 'ArrowLeft':
      target = (current + count - 1) % count;
      break;
    case 'ArrowRight':
      target = (current + 1) % count;
      break;
    case 'Home':
      target = 0;
      break;
    case 'End':
      target = count - 1;
      break;
    default:
      return;
  }
  event.preventDefault();
  activate(props.items[target].key);
  await nextTick();
  tablist.value?.querySelector<HTMLButtonElement>('[aria-selected="true"]')?.focus({ preventScroll: true });
}

watch(
  [tablist, () => props.activeTab, () => props.items],
  () => {
    const list = tablist.value;
    const active = list?.querySelector<HTMLElement>('[aria-selected="true"]');
    if (!list || !active) return;
    const listBox = list.getBoundingClientRect();
    const tabBox = active.getBoundingClientRect();
    if (tabBox.left < listBox.left) list.scrollLeft -= listBox.left - tabBox.left;
    if (tabBox.right > listBox.right) list.scrollLeft += tabBox.right - listBox.right;
  },
  { flush: 'post' },
);
</script>
