<template>
  <details class="library">
    <summary>{{ $t('tools.library') }} · {{ saved.items.value.length }} / {{ history.items.value.length }}</summary>
    <small>{{ $t('tools.privacy') }}</small>
    <a-button size="small" :disabled="!Object.keys(current.params).length" @click="saveCurrent">{{
      $t('tools.save')
    }}</a-button>
    <section v-for="(list, index) in [saved, history]" :key="index">
      <header>
        <strong>{{ $t(index ? 'tools.history' : 'tools.saved') }}</strong>
        <a-button v-if="list.items.value.length" size="mini" type="text" @click="update(list, [])">{{
          $t('tools.clear')
        }}</a-button>
      </header>
      <small v-if="!list.items.value.length">{{ $t('shared.state.empty') }}</small>
      <article v-for="item in list.items.value" :key="item.time">
        <div>{{ operation(item)?.title }} · {{ new Date(item.time).toLocaleString() }}</div>
        <small v-if="item.status">HTTP {{ item.status }} · {{ item.ms }} ms</small>
        <small>{{ Object.values(item.params).join(' · ') }}</small>
        <small v-if="item.partial">{{ $t('tools.skipped') }}</small>
        <div>
          <a-button size="mini" :disabled="busy" @click="$emit('restore', item, false)">{{
            $t('tools.fill')
          }}</a-button>
          <a-button
            v-if="index && !item.partial && replayable(item)"
            type="outline"
            :disabled="busy"
            size="mini"
            @click="$emit('restore', item, true)"
            >{{ $t('tools.replay') }}</a-button
          >
          <a-button
            type="text"
            status="danger"
            size="mini"
            @click="
              update(
                list,
                list.items.value.filter((row) => row !== item),
              )
            "
            >{{ $t('components.delete') }}</a-button
          >
        </div>
      </article>
    </section>
  </details>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { computed } from 'vue';

import { useConsoleList } from '@/domains/developer/consolePreferences';
import type { Entry } from '@/domains/developer/debugParameters';
import { safeParameters, validEntry } from '@/domains/developer/debugParameters';
import type { Catalog, Operation } from '@/domains/developer/explorer';
import { t } from '@/locales';

const props = defineProps<{
  keyId: number;
  data: Catalog;
  op: Operation;
  values: Record<string, string>;
  busy: boolean;
  canReplay: (op: Operation) => boolean;
}>();
defineEmits<{ restore: [item: Entry, execute: boolean] }>();
const slot = () => `${props.keyId}:${props.data.release}`;
const valid = (value: unknown): value is Entry => validEntry(value, props.data.catalog.detail);
const saved = useConsoleList(() => `saved:${slot()}`, valid, 20);
const history = useConsoleList(() => `history:${slot()}`, valid, 20, true);
const current = computed(() => safeParameters(props.op, props.values));
const operation = (item: Entry) => props.data.catalog.detail.find((o) => o.id === item.id);
function replayable(item: Entry) {
  const op = operation(item);
  return !!op && props.canReplay(op);
}
function update(list: typeof saved, rows: Entry[]) {
  if (!list.save(rows)) Message.warning(t('tools.storage'));
}
function saveCurrent() {
  const entry = { ...current.value, id: props.op.id, time: Date.now() };
  if (!Object.keys(entry.params).length) return;
  update(saved, [
    entry,
    ...saved.items.value.filter(
      (row) => row.id !== entry.id || JSON.stringify(row.params) !== JSON.stringify(entry.params),
    ),
  ]);
}
function remember(status: number, ms: number) {
  update(history, [{ ...current.value, id: props.op.id, time: Date.now(), status, ms }, ...history.items.value]);
}
defineExpose({ remember });
</script>
<style scoped>
.library {
  font-size: 12px;
  color: var(--color-text-2);
  overflow-wrap: anywhere;
  border: 1px solid var(--color-border-2);
  padding: 8px 12px;
  border-radius: var(--border-radius-medium);
}
summary {
  cursor: pointer;
  color: rgb(var(--primary-6));
}
header,
article div {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
header {
  justify-content: space-between;
  margin-top: 10px;
}
small {
  display: block;
  margin: 4px 0;
  font-size: 12px;
}
section {
  max-height: 230px;
  overflow: auto;
}
article {
  padding: 6px 0;
  border-top: 1px solid var(--color-border-2);
}
</style>
