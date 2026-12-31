<template>
  <a-modal
    v-model:visible="remarkVisible"
    :title="$t('serviceConsole.remark.dialogHeader')"
    width="min(448px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.remark.save')"
    :cancel-text="$t('common.cancel')"
    :ok-loading="remarkSubmitting"
    :on-before-ok="submitRemark"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.remark.dialogHeader')"
  >
    <a-textarea
      v-model="remarkForm.remark"
      :auto-size="{ minRows: 4, maxRows: 6 }"
      :max-length="120"
      :placeholder="$t('serviceConsole.remark.placeholder')"
    />
  </a-modal>
</template>
<script setup lang="ts">
import { useServiceConsoleContext } from '../context';

const { remarkVisible, remarkSubmitting, remarkForm, submitRemark } = useServiceConsoleContext();
</script>
