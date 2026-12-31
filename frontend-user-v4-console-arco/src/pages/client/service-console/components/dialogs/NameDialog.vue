<template>
  <a-modal
    v-model:visible="nameVisible"
    :title="$t('serviceConsole.nameDialog.title')"
    width="min(448px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.nameDialog.saveName')"
    :cancel-text="$t('serviceConsole.nameDialog.cancel')"
    :ok-loading="nameSubmitting"
    :on-before-ok="submitName"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.nameDialog.title')"
  >
    <a-input v-model="nameForm.name" :max-length="120" :placeholder="$t('serviceConsole.nameDialog.namePlaceholder')" />
  </a-modal>
</template>
<script setup lang="ts">
import { useServiceConsoleContext } from '../context';

const { nameVisible, nameSubmitting, nameForm, submitName } = useServiceConsoleContext();
</script>
