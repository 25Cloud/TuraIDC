<template>
  <div class="code-box">
    <div class="code-head">
      <slot />
      <a-button size="small" type="text" @click="copy">{{ $t('apiKeys.upstream.copy') }}</a-button>
    </div>
    <pre><code>{{ text }}</code></pre>
  </div>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';

import { t } from '@/locales';

const props = defineProps<{ text: string }>();
async function copy() {
  try {
    await navigator.clipboard.writeText(props.text);
    Message.success(t('common.copiedToClipboard'));
  } catch {
    Message.error(t('common.copyFailedManual'));
  }
}
</script>
<style scoped>
.code-box {
  background: var(--color-fill-1);
  min-width: 0;
}
.code-head {
  padding: 8px 12px;
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
  border-bottom: 1px solid var(--color-border-2);
}
pre {
  font:
    12px/1.75 ui-monospace,
    Consolas,
    monospace;
  overflow: auto;
  max-height: 460px;
  padding: 14px;
  margin: 0;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  color: var(--color-text-1);
}
</style>
