<template>
  <form v-if="editing" class="field-editor" @submit.prevent="submit" @keydown.esc.prevent="cancel">
    <a-input
      ref="input"
      v-model="draft"
      :input-attrs="{ 'aria-label': label, inputmode: field === 'qq' ? 'numeric' : 'text' }"
      :max-length="field === 'qq' ? 20 : 50"
      :placeholder="field === 'qq' ? $t('profile.qqPlaceholder') : $t('profile.usernamePlaceholder')"
      :disabled="busy"
    />
    <div class="field-actions">
      <button type="submit" :aria-label="$t('profile.saveProfile')" :disabled="busy">{{ $t('profile.save') }}</button>
      <button type="button" :disabled="busy" @click="cancel">{{ $t('common.cancel') }}</button>
    </div>
  </form>
  <template v-else>
    <span>{{ value || $t('profile.none') }}</span>
    <button
      ref="trigger"
      type="button"
      class="edit-button"
      :title="$t('profile.editField', { label })"
      :aria-label="$t('profile.editField', { label })"
      :disabled="busy"
      @click="begin"
    >
      <service-icon name="edit" />
    </button>
  </template>
</template>
<script setup lang="ts">
import { nextTick, ref } from 'vue';

import ServiceIcon from '../services/ServiceIcon.vue';

const props = defineProps<{
  field: 'nickname' | 'qq';
  label: string;
  value: string;
  busy: boolean;
  save: (field: 'nickname' | 'qq', value: string) => Promise<boolean>;
}>();

// 仅保存当前行时才写入接口，放弃修改不会污染其他账户页面。
const editing = ref(false);
const draft = ref('');
const input = ref<{ focus: () => void }>();
const trigger = ref<HTMLButtonElement>();

async function begin() {
  draft.value = props.value;
  editing.value = true;
  await nextTick();
  input.value?.focus();
}

async function close() {
  editing.value = false;
  draft.value = '';
  await nextTick();
  trigger.value?.focus();
}

function cancel() {
  if (!props.busy) void close();
}

async function submit() {
  if (props.busy) return;
  if (await props.save(props.field, draft.value)) await close();
}
</script>
<style scoped lang="less">
.field-editor,
.field-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0 10px;
  min-width: 0;
}

.field-editor :deep(.arco-input-wrapper) {
  width: 200px;
  max-width: 100%;
}

button {
  padding: 0;
  border: 0;
  background: transparent;
  color: rgb(var(--primary-6));
  cursor: pointer;
  font: inherit;
  min-height: var(--fs-control-height);
  transition: color 0.3s;

  &:hover {
    color: rgb(var(--primary-5));
    text-decoration: underline;
  }
  &:disabled {
    color: var(--color-text-4);
    cursor: default;
  }
}

.edit-button {
  display: inline-grid;
  place-items: center;
  flex: none;
  color: var(--color-text-2);
  width: var(--fs-control-height);
  margin-block: -3.5px;
}

@media (width <= 768px) {
  .edit-button {
    margin-block: 0;
  }
  .field-editor,
  .field-editor :deep(.arco-input-wrapper) {
    width: 100%;
  }
  .field-actions {
    margin-inline-start: auto;
  }
}
</style>
