<template>
  <a-modal
    v-model:visible="rescueVisible"
    :title="$t('serviceConsole.rescue.dialogHeader')"
    width="min(512px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.rescue.confirm')"
    :cancel-text="$t('common.cancel')"
    :ok-loading="actionLoading"
    :on-before-ok="submitRescue"
    :ok-button-props="{ status: 'warning' }"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.rescue.dialogHeader')"
  >
    <a-alert type="warning" :title="$t('serviceConsole.rescue.dialogMessage')" />
    <div class="dialog-form">
      <div class="dialog-field">
        <span>{{ $t('serviceConsole.rescue.title') }}</span>
        <a-select
          v-model="rescueState.system"
          v-model:popup-visible="selectPopups.field1"
          :placeholder="$t('serviceConsole.rescue.placeholder')"
          role="combobox"
          :aria-label="$t('serviceConsole.rescue.placeholder')"
          :aria-expanded="Boolean(selectPopups.field1)"
        >
          <a-option
            :label="$t('serviceConsole.rescue.linux')"
            value="1"
            role="option"
            :aria-selected="String(rescueState.system ?? '') === String('1')"
          />
          <a-option
            :label="$t('serviceConsole.rescue.windows')"
            value="2"
            role="option"
            :aria-selected="String(rescueState.system ?? '') === String('2')"
          />
        </a-select>
      </div>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import { useServiceConsoleContext } from '../context';

const { rescueVisible, rescueState, actionLoading, submitRescue } = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
