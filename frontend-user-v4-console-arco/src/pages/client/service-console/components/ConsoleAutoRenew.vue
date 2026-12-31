<template>
  <div class="console-auto-renew-line">
    <span>{{ $t('serviceConsole.autoRenew') }}</span>
    <a-switch
      size="small"
      :model-value="autoRenewEnabled"
      role="switch"
      :aria-label="$t('serviceConsole.autoRenew')"
      :aria-checked="autoRenewEnabled"
      :aria-disabled="!canToggleAutoRenew"
      :tabindex="canToggleAutoRenew ? 0 : -1"
      :disabled="!canToggleAutoRenew"
      :loading="autoRenewLoading"
      @update:model-value="handleToggleAutoRenew"
      @keydown.enter.prevent="toggleAutoRenewByKeyboard"
      @keydown.space.prevent="toggleAutoRenewByKeyboard"
    />
    <small v-if="autoRenewMessage" class="console-auto-renew-status" role="status">
      {{ autoRenewMessage }}
    </small>
  </div>
</template>
<script setup lang="ts">
import { computed } from 'vue';

import { t } from '@/locales';

import { useServiceConsoleContext } from './context';

const { detail, autoRenewLoading, handleToggleAutoRenew } = useServiceConsoleContext();

const autoRenewEnabled = computed(() => Number(detail.value.auto_renew) === 1);
const canToggleAutoRenew = computed(
  () => !autoRenewLoading.value && (autoRenewEnabled.value || detail.value.auto_renewal?.available === true),
);
const autoRenewMessage = computed(() => {
  const renewal = detail.value.auto_renewal;
  if (!renewal) return '';
  if (renewal.fulfillment) return t(`serviceConsole.renewalStatus.${renewal.fulfillment}`);
  if (renewal.reason) return t(`serviceConsole.renewalStatus.${renewal.reason}`);
  if (!renewal.next_charge_date || !renewal.estimated_amount) return '';
  return t(
    autoRenewEnabled.value ? 'serviceConsole.renewalStatus.scheduled' : 'serviceConsole.renewalStatus.estimate',
    { date: renewal.next_charge_date, amount: renewal.estimated_amount },
  );
});

function toggleAutoRenewByKeyboard() {
  if (canToggleAutoRenew.value) void handleToggleAutoRenew(!autoRenewEnabled.value);
}
</script>
