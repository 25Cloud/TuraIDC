<template>
  <button
    type="button"
    class="password-toggle"
    :aria-label="modelValue ? $t('serviceConsole.hidePassword') : $t('serviceConsole.showPassword')"
    :aria-pressed="modelValue"
    @click="$emit('update:modelValue', !modelValue)"
  >
    <browse-icon v-if="modelValue" aria-hidden="true" />
    <browse-off-icon v-else aria-hidden="true" />
  </button>
</template>
<script setup lang="ts">
import { IconEye as BrowseIcon, IconEyeInvisible as BrowseOffIcon } from '@arco-design/web-vue/es/icon';

defineProps<{ modelValue: boolean }>();
defineEmits<{ 'update:modelValue': [value: boolean] }>();
</script>
<style scoped>
.password-toggle {
  background: none;
  border: none;
  cursor: pointer;
  padding: 2px;
  color: var(--color-text-2);
  display: inline-flex;
  align-items: center;
}

.password-toggle:focus-visible {
  outline: 2px solid rgb(var(--primary-6));
  outline-offset: 1px;
}
</style>
