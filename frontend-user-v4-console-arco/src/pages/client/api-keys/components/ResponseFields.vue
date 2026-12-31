<template>
  <details class="fields" @toggle="load">
    <summary>{{ $t('tools.fields') }}</summary>
    <a-spin v-if="busy" />
    <small v-else-if="!rows.length">{{ $t('tools.noFields') }}</small>
    <div v-for="row in rows" :key="row.name">
      <code>{{ row.name }}</code> · {{ row.type }}<br />{{ row.description }}
    </div>
  </details>
</template>
<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue';

import { apiBaseUrl } from '@/utils/request';

const props = defineProps<{ id: string; release: number; prefix: string }>();
const rows = ref<{ name: string; type: string; description: string }[]>([]);
const busy = ref(false);
let controller: AbortController | undefined;
onBeforeUnmount(() => controller?.abort());
async function load(event: Event) {
  if (!(event.target as HTMLDetailsElement).open || busy.value || rows.value.length) return;
  busy.value = true;
  controller = new AbortController();
  const timer = setTimeout(() => controller?.abort(), 15000);
  try {
    const lang = props.prefix || 'root/';
    const url = `${apiBaseUrl.replace(/\/api\/?$/, '')}/api/v2/site/api-docs/${lang}reference/${encodeURIComponent(
      props.id,
    )}`;
    const response = await fetch(url, { credentials: 'omit', redirect: 'error', signal: controller.signal });
    const { data } = await response.json();
    if (
      response.ok &&
      data?.release === props.release &&
      data.operation?.id === props.id &&
      Array.isArray(data.operation.fields)
    ) {
      rows.value = data.operation.fields;
    }
  } catch {
    /* 说明不可用时保留独立的文档链接 */
  } finally {
    clearTimeout(timer);
    busy.value = false;
  }
}
</script>
<style scoped>
.fields {
  max-height: 320px;
  overflow: auto;
  font-size: 12px;
  overflow-wrap: anywhere;
  color: var(--color-text-2);
}
summary {
  cursor: pointer;
  color: rgb(var(--primary-6));
}
.fields div {
  padding: 6px 0;
  border-bottom: 1px solid var(--color-border-2);
}
code {
  color: var(--color-text-1);
}
</style>
