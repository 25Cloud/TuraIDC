<template>
  <a-modal
    v-model:visible="renewVisible"
    :title="$t('serviceConsole.renewDialog.title')"
    width="min(544px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.renewDialog.createInvoice')"
    :cancel-text="$t('serviceConsole.renewDialog.cancel')"
    :ok-loading="renewSubmitting"
    :on-before-ok="submitRenew"
    :ok-button-props="{ disabled: !renewForm.billing_cycle || renewLoading }"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.renewDialog.title')"
  >
    <loading-state :loading="renewLoading" :text="$t('serviceConsole.renewDialog.loading')" compact>
      <template v-if="renewData">
        <a-radio-group
          v-model="renewForm.billing_cycle"
          class="renew-cycle-group"
          type="button"
          @change="handleRenewCycleChange"
        >
          <a-radio v-for="cycle in renewData.cycles || []" :key="cycle.billing_cycle" :value="cycle.billing_cycle">
            {{ cycle.billing_cycle_label }} · ¥{{ formatMoney(cycle.amount) }}
          </a-radio>
        </a-radio-group>
        <div v-if="renewCoupons.length" class="renew-coupon-row">
          <span>{{ $t('serviceConsole.renewDialog.couponDiscount') }}</span>
          <a-select
            v-model:popup-visible="selectPopups.field1"
            :model-value="renewForm.user_coupon_id || undefined"
            allow-clear
            :placeholder="$t('serviceConsole.renewDialog.couponPlaceholder')"
            role="combobox"
            :aria-label="$t('serviceConsole.renewDialog.couponPlaceholder')"
            :aria-expanded="Boolean(selectPopups.field1)"
            @change="handleRenewCouponChange"
          >
            <a-option
              v-for="coupon in renewCoupons"
              :key="coupon.id"
              :label="`${coupon.name} · ${coupon.discount_label}`"
              :value="coupon.id"
              role="option"
              :aria-selected="String((renewForm.user_coupon_id || undefined) ?? '') === String(coupon.id ?? '')"
            />
          </a-select>
        </div>
        <div v-if="renewHasAgentDiscount" class="renew-agent-discount">
          <span class="renew-original-amount"
            >{{ $t('serviceConsole.renewDialog.originalPrice') }} ¥{{ renewOriginalAmount }}</span
          >
          <span class="renew-agent-label"
            >{{ renewDiscountLabel }}（{{ renewAgentGroupName }}）{{ renewAgentDiscountRate / 10
            }}{{ $t('serviceConsole.renewDialog.discountSuffix') }}</span
          >
        </div>
        <div class="renew-total-line">
          <span>{{ $t('serviceConsole.renewDialog.totalDue') }}</span>
          <strong>¥{{ renewAmount }}</strong>
        </div>
      </template>
      <a-empty v-else-if="!renewLoading" :description="$t('serviceConsole.renewDialog.noRenewCycle')" />
    </loading-state>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import LoadingState from '@/components/state/LoadingState.vue';

import { useServiceConsoleContext } from '../context';

const {
  renewVisible,
  renewLoading,
  renewSubmitting,
  renewData,
  renewForm,
  renewAmount,
  renewOriginalAmount,
  renewAgentDiscountRate,
  renewAgentGroupName,
  renewDiscountLabel,
  renewHasAgentDiscount,
  renewCoupons,
  formatMoney,
  handleRenewCycleChange,
  handleRenewCouponChange,
  submitRenew,
} = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
<style scoped lang="less">
.renew-agent-discount {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-top: 16px;

  .renew-original-amount {
    color: var(--color-text-3);
    font-size: 13px;
    text-decoration: line-through;
  }

  .renew-agent-label {
    color: rgb(var(--primary-6));
    font-size: 13px;
    font-weight: 600;
  }
}
</style>
