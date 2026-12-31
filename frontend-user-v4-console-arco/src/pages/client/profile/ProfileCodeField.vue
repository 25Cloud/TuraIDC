<template>
  <a-form-item :label="label">
    <div class="bind-code-row">
      <a-input
        v-model="code"
        :input-attrs="{ 'aria-label': label, inputmode: 'numeric', autocomplete: 'one-time-code' }"
        :placeholder="placeholder || $t('profile.codeRequired')"
        :max-length="6"
      />
      <a-button type="outline" :disabled="sender.disabled" @click="sender.send">
        {{ sender.remaining > 0 ? `${sender.remaining}s` : $t('clientAuth.register.sendCode') }}
      </a-button>
    </div>
  </a-form-item>
</template>
<script setup lang="ts">
defineProps<{
  label: string;
  placeholder?: string;
  sender: { remaining: number; disabled: boolean; send: () => Promise<void> };
}>();

const code = defineModel<string>({ required: true });
</script>
<style scoped lang="less">
.bind-code-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 8px;
  width: 100%;

  .arco-btn {
    min-width: 112px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
  }
}

@media (width <= 480px) {
  .bind-code-row .arco-btn {
    min-width: 96px;
    padding-inline: 8px;
  }
}
</style>
