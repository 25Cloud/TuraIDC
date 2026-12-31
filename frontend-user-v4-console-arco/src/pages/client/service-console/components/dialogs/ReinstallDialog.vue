<template>
  <a-modal
    v-model:visible="reinstallVisible"
    :title="$t('serviceConsole.reinstall.title')"
    width="min(544px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.reinstall.submit')"
    :cancel-text="$t('serviceConsole.reinstall.cancel')"
    :ok-loading="actionLoading"
    :on-before-ok="submitReinstall"
    :ok-button-props="{ disabled: !reinstallState.os_id || reinstallRunning }"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.reinstall.title')"
  >
    <loading-state :loading="reinstallState.loading" :text="$t('serviceConsole.reinstall.loading')" compact>
      <div class="dialog-form">
        <div class="dialog-field">
          <span>{{ $t('serviceConsole.reinstall.osGroup') }}</span>
          <a-select
            v-model="reinstallState.os_group"
            v-model:popup-visible="selectPopups.field1"
            :placeholder="$t('serviceConsole.reinstall.osGroupPlaceholder')"
            role="combobox"
            :aria-label="$t('serviceConsole.reinstall.osGroupPlaceholder')"
            :aria-expanded="Boolean(selectPopups.field1)"
            @change="handleReinstallGroupChange"
          >
            <a-option
              v-for="group in reinstallGroupedOptions"
              :key="group.group_name"
              :label="group.group_name"
              :value="group.group_name"
              role="option"
              :aria-selected="String(reinstallState.os_group ?? '') === String(group.group_name ?? '')"
            />
          </a-select>
        </div>
        <div class="dialog-field">
          <span>{{ $t('serviceConsole.reinstall.osVersion') }}</span>
          <a-select
            v-model="reinstallState.os_id"
            v-model:popup-visible="selectPopups.field2"
            :placeholder="$t('serviceConsole.reinstall.osVersionPlaceholder')"
            role="combobox"
            :aria-label="$t('serviceConsole.reinstall.osVersionPlaceholder')"
            :aria-expanded="Boolean(selectPopups.field2)"
          >
            <a-option
              v-for="item in currentReinstallOptions"
              :key="item.os_id"
              :label="item.name"
              :value="item.os_id"
              role="option"
              :aria-selected="String(reinstallState.os_id ?? '') === String(item.os_id ?? '')"
            />
          </a-select>
        </div>
      </div>
    </loading-state>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import LoadingState from '@/components/state/LoadingState.vue';

import { useServiceConsoleContext } from '../context';

const {
  reinstallVisible,
  reinstallState,
  reinstallRunning,
  actionLoading,
  reinstallGroupedOptions,
  currentReinstallOptions,
  handleReinstallGroupChange,
  submitReinstall,
} = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
