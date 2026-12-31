<template>
  <a-modal
    v-model:visible="ruleVisible"
    :title="$t('serviceConsole.security.addRuleHeader')"
    width="min(544px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.securityGroup.create')"
    :cancel-text="$t('common.cancel')"
    :ok-loading="securityState.submitting"
    :on-before-ok="submitSecurityRule"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.security.addRuleHeader')"
  >
    <div class="dialog-form">
      <div class="dialog-field">
        <span>{{ $t('serviceConsole.securityGroup.direction') }}</span>
        <a-select
          v-model="ruleForm.direction"
          v-model:popup-visible="selectPopups.field1"
          :placeholder="$t('serviceConsole.securityGroup.directionPlaceholder')"
          role="combobox"
          :aria-label="$t('serviceConsole.securityGroup.directionPlaceholder')"
          :aria-expanded="Boolean(selectPopups.field1)"
        >
          <a-option
            v-for="item in securityState.directions"
            :key="item.value"
            :label="item.label"
            :value="item.value"
            role="option"
            :aria-selected="String(ruleForm.direction ?? '') === String(item.value ?? '')"
          />
        </a-select>
      </div>
      <div class="dialog-field">
        <span>{{ $t('serviceConsole.securityGroup.protocol') }}</span>
        <a-select
          v-model="ruleForm.protocol"
          v-model:popup-visible="selectPopups.field2"
          :placeholder="$t('serviceConsole.securityGroup.protocolPlaceholder')"
          role="combobox"
          :aria-label="$t('serviceConsole.securityGroup.protocolPlaceholder')"
          :aria-expanded="Boolean(selectPopups.field2)"
          @change="onProtocolChange"
        >
          <a-option
            v-for="item in securityState.protocols"
            :key="item.value"
            :label="item.label"
            :value="item.value"
            role="option"
            :aria-selected="String(ruleForm.protocol ?? '') === String(item.value ?? '')"
          />
        </a-select>
      </div>
      <label>
        <span>{{ $t('serviceConsole.securityGroup.port') }}</span>
        <a-input
          v-model="ruleForm.port"
          :placeholder="
            isPortDisabled
              ? isAllPortProtocol
                ? $t('serviceConsole.security.portPlaceholderAll')
                : $t('serviceConsole.security.portPlaceholderNone')
              : $t('serviceConsole.security.portPlaceholderExample')
          "
          :disabled="isPortDisabled"
        />
      </label>
      <label>
        <span>{{ $t('serviceConsole.securityGroup.ipRange') }}</span>
        <a-input v-model="ruleForm.ip" :placeholder="$t('serviceConsole.securityGroup.ipPlaceholder')" />
      </label>
      <label v-if="!securityState.instanceScoped">
        <span>{{ $t('serviceConsole.securityGroup.remark') }}</span>
        <a-textarea
          v-model="ruleForm.description"
          :auto-size="{ minRows: 3, maxRows: 5 }"
          :max-length="200"
          :placeholder="$t('serviceConsole.securityGroup.remarkPlaceholder')"
        />
      </label>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import { useServiceConsoleContext } from '../context';

const {
  ruleVisible,
  ruleForm,
  securityState,
  isPortDisabled,
  isAllPortProtocol,
  onProtocolChange,
  submitSecurityRule,
} = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
