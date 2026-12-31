<template>
  <a-modal
    v-model:visible="natVisible"
    :title="$t('serviceConsole.nat.addForwardHeader')"
    :ok-text="$t('serviceConsole.nat.createBtn')"
    :ok-loading="natState.submitting"
    :on-before-ok="submitNatForwarding"
    class="console-operation-modal"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.nat.addForwardHeader')"
    :mask-closable="false"
  >
    <a-form :model="natForm" label-align="right" auto-label-width>
      <a-form-item :label="$t('serviceConsole.nat.nameLabel')" required field="name">
        <a-input v-model="natForm.name" :placeholder="$t('serviceConsole.nat.namePlaceholder')" :max-length="255" />
      </a-form-item>
      <a-form-item :label="$t('serviceConsole.nat.publicPortLabel')" field="ext_port">
        <a-input
          v-model="natForm.ext_port"
          :placeholder="$t('serviceConsole.nat.internalPlaceholder')"
          :max-length="5"
        />
      </a-form-item>
      <a-form-item :label="$t('serviceConsole.nat.internalPortLabel')" required field="int_port">
        <a-input v-model="natForm.int_port" :placeholder="$t('serviceConsole.nat.portPlaceholder')" :max-length="5" />
      </a-form-item>
      <a-form-item :label="$t('serviceConsole.nat.protocolLabel')" required field="protocol">
        <a-select
          v-model="natForm.protocol"
          v-model:popup-visible="selectPopups.field1"
          :placeholder="$t('serviceConsole.nat.protocolPlaceholder')"
          role="combobox"
          :aria-label="$t('serviceConsole.nat.protocolPlaceholder')"
          :aria-expanded="Boolean(selectPopups.field1)"
        >
          <a-option
            v-for="protocol in natState.protocols"
            :key="String(protocol.value)"
            :value="String(protocol.value)"
            :label="protocol.label"
            role="option"
            :aria-selected="String(natForm.protocol ?? '') === String(String(protocol.value) ?? '')"
          />
        </a-select>
      </a-form-item>
    </a-form>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import { useServiceConsoleContext } from '../context';

const { natVisible, natForm, natState, submitNatForwarding } = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
