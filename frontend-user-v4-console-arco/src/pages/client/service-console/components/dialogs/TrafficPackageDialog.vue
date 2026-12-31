<template>
  <a-modal
    v-model:visible="trafficVisible"
    :title="$t('serviceConsole.traffic.title')"
    width="min(576px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.traffic.createInvoice')"
    :cancel-text="$t('serviceConsole.traffic.cancel')"
    :ok-loading="trafficSubmitting"
    :on-before-ok="submitTrafficPackageOrder"
    :ok-button-props="{
      disabled: trafficLoading || trafficQuoting || !trafficForm.target_value || !trafficPackages.length,
    }"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.traffic.title')"
  >
    <loading-state :loading="trafficLoading" :text="$t('serviceConsole.traffic.loading')" compact>
      <template v-if="trafficData?.supported !== false && trafficPackages.length">
        <div class="traffic-summary">
          <div>
            <span>{{ $t('serviceConsole.traffic.currentUsage') }}</span>
            <strong
              >{{ trafficData?.traffic?.usage_label || detail.traffic?.usage_label || '0G' }} /
              {{
                trafficData?.traffic?.limit_label ||
                detail.traffic?.limit_label ||
                $t('serviceConsole.traffic.unlimited')
              }}</strong
            >
          </div>
          <div>
            <span>{{ $t('serviceConsole.traffic.remainingUsage') }}</span>
            <strong>{{
              trafficData?.traffic?.remaining_label ||
              detail.traffic?.remaining_label ||
              $t('serviceConsole.traffic.unlimited')
            }}</strong>
          </div>
        </div>
        <a-radio-group
          v-model="trafficForm.target_value"
          class="traffic-package-group"
          type="button"
          @change="handleTrafficPackageChange"
        >
          <a-radio
            v-for="item in trafficPackages"
            :key="String(item.target_value)"
            :value="Number(item.target_value || 0)"
          >
            <span class="traffic-package-option">
              <strong>{{ item.target_label || item.label || `${item.target_value}G` }}</strong>
              <em>¥{{ formatMoney(item.price || 0) }}</em>
            </span>
          </a-radio>
        </a-radio-group>
        <div class="traffic-total-line">
          <span>{{
            selectedTrafficPackage?.target_label ||
            selectedTrafficPackage?.label ||
            $t('serviceConsole.traffic.selectedTier')
          }}</span>
          <strong>{{ trafficQuoting ? $t('serviceConsole.traffic.quoting') : `¥${trafficPayableAmount}` }}</strong>
        </div>
      </template>
      <a-empty
        v-else-if="!trafficLoading"
        :description="trafficData?.message || $t('serviceConsole.traffic.noPackages')"
      />
    </loading-state>
  </a-modal>
</template>
<script setup lang="ts">
import LoadingState from '@/components/state/LoadingState.vue';

import { useServiceConsoleContext } from '../context';

const {
  detail,
  trafficVisible,
  trafficLoading,
  trafficQuoting,
  trafficSubmitting,
  trafficData,
  trafficForm,
  trafficPackages,
  selectedTrafficPackage,
  trafficPayableAmount,
  formatMoney,
  handleTrafficPackageChange,
  submitTrafficPackageOrder,
} = useServiceConsoleContext();
</script>
