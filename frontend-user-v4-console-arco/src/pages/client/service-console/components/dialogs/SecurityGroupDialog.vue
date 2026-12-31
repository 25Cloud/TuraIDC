<template>
  <a-modal
    v-model:visible="groupVisible"
    :title="$t('serviceConsole.securityGroup.title')"
    width="min(480px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.securityGroup.create')"
    :cancel-text="$t('serviceConsole.securityGroup.cancel')"
    :ok-loading="securityState.submitting"
    :on-before-ok="submitSecurityGroup"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.securityGroup.title')"
  >
    <div class="dialog-form">
      <label>
        <span>{{ $t('serviceConsole.securityGroup.name') }}</span>
        <a-input
          v-model="groupForm.name"
          :max-length="64"
          :placeholder="$t('serviceConsole.securityGroup.namePlaceholder')"
        />
      </label>
      <label>
        <span>{{ $t('serviceConsole.securityGroup.description') }}</span>
        <a-textarea
          v-model="groupForm.description"
          :auto-size="{ minRows: 3, maxRows: 5 }"
          :max-length="200"
          :placeholder="$t('serviceConsole.securityGroup.descriptionPlaceholder')"
        />
      </label>
    </div>
  </a-modal>
</template>
<script setup lang="ts">
import { useServiceConsoleContext } from '../context';

const { groupVisible, groupForm, securityState, submitSecurityGroup } = useServiceConsoleContext();
</script>
