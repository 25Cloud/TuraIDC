<template>
  <a-alert v-if="isExpiringSoon" type="warning" class="console-alert">
    {{ $t('serviceConsole.alerts.expiringSoon', { time: detail.expires_at }) }}
    <template v-if="!isTrialMachine" #action>
      <a-button type="text" @click="openRenewDialog">{{ $t('serviceConsole.alerts.renewNow') }}</a-button>
    </template>
  </a-alert>

  <a-alert v-if="!canManageConsole" type="info" class="console-alert">
    {{ $t('serviceConsole.alerts.readOnlyNotice') }}
  </a-alert>
</template>
<script setup lang="ts">
import { computed } from 'vue';

import { useServiceConsoleContext } from './context';

const { detail, isTrialMachine, canManageConsole, openRenewDialog } = useServiceConsoleContext();

const isExpiringSoon = computed(() => {
  if (!detail.value.expires_at) return false;
  const expiresAt = new Date(String(detail.value.expires_at).replace(/-/g, '/')).getTime();
  if (!Number.isFinite(expiresAt)) return false;

  return expiresAt - Date.now() <= 7 * 24 * 60 * 60 * 1000;
});
</script>
