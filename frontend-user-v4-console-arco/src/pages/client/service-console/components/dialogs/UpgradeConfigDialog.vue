<template>
  <a-modal
    v-model:visible="upgradeVisible"
    :title="$t('serviceConsole.upgrade.title')"
    width="min(608px, calc(100vw - 32px))"
    unmount-on-close
    :ok-text="$t('serviceConsole.upgrade.createInvoice')"
    :cancel-text="$t('serviceConsole.upgrade.cancel')"
    :ok-loading="upgradeSubmitting"
    :on-before-ok="submitUpgradeOrder"
    :ok-button-props="{ disabled: upgradeSubmitBlocked }"
    class="console-operation-modal"
    :mask-closable="false"
    role="dialog"
    aria-modal="true"
    :aria-label="$t('serviceConsole.upgrade.title')"
  >
    <loading-state :loading="upgradeLoading" :text="$t('serviceConsole.upgrade.loading')" compact>
      <template v-if="upgradeOptions.length">
        <section class="upgrade-current">
          <div class="upgrade-current__title">{{ $t('serviceConsole.upgrade.currentConfig') }}</div>
          <div class="upgrade-current__grid">
            <div v-for="row in currentConfigRows" :key="`${row.label}-${row.value}`" class="upgrade-current__item">
              <span>{{ row.label }}</span>
              <strong>{{ row.value }}</strong>
            </div>
          </div>
        </section>

        <section class="upgrade-target">
          <div class="upgrade-current__title">{{ $t('serviceConsole.upgrade.targetConfig') }}</div>
          <a-radio-group
            v-model="upgradeForm.product_id"
            class="upgrade-option-group"
            type="button"
            @change="handleUpgradeOptionChange"
          >
            <a-radio v-for="item in upgradeOptions" :key="String(item.product_id)" :value="String(item.product_id)">
              <span class="upgrade-option">
                <strong>{{ item.name || `#${item.product_id}` }}</strong>
                <em v-if="item.price !== undefined && item.price !== ''">¥{{ formatMoney(item.price) }}</em>
              </span>
            </a-radio>
          </a-radio-group>

          <a-form :model="upgradeForm" layout="vertical" class="upgrade-form">
            <a-form-item
              v-if="upgradeCycleOptions.length > 1"
              field="billing_cycle"
              :label="$t('serviceConsole.upgrade.targetCycle')"
            >
              <a-select
                v-model="upgradeForm.billing_cycle"
                v-model:popup-visible="selectPopups.field1"
                role="combobox"
                :aria-label="$t('serviceConsole.upgrade.targetCycle')"
                :aria-expanded="Boolean(selectPopups.field1)"
                @change="handleUpgradeCycleChange"
              >
                <a-option
                  v-for="option in upgradeCycleOptions.map((cycle) => ({ label: cycle, value: cycle }))"
                  :key="String(option.value)"
                  :value="option.value"
                  :label="option.label"
                  role="option"
                  :aria-selected="String(upgradeForm.billing_cycle ?? '') === String(option.value ?? '')"
                />
              </a-select>
            </a-form-item>
            <a-alert v-if="selectedUpgradeOption?.requires_restart" type="warning">
              {{ $t('serviceConsole.upgrade.restart', { amount: selectedUpgradeOption.renew_price }) }}
            </a-alert>
            <a-form-item v-else :label="$t('serviceConsole.upgrade.promoCode')" field="promo_code">
              <a-input
                v-model="upgradeForm.promo_code"
                :placeholder="$t('serviceConsole.upgrade.promoCodePlaceholder')"
                @blur="reapplyUpgradePromoCode"
                @press-enter="reapplyUpgradePromoCode"
              />
            </a-form-item>
          </a-form>
        </section>

        <div class="upgrade-total-line">
          <span>{{ upgradeOptionName }}</span>
          <strong v-if="upgradeQuoting">{{ $t('serviceConsole.upgrade.quoting') }}</strong>
          <strong v-else-if="upgradeQuoteKind === 'payable'">¥{{ upgradePayableAmount }}</strong>
          <strong v-else-if="upgradeQuoteKind === 'free'">{{ $t('serviceConsole.upgrade.noExtraCharge') }}</strong>
          <strong v-else-if="upgradeQuoteKind === 'downgrade'" class="is-downgrade">
            -¥{{ formatMoney(Math.abs(upgradeQuoteAmount ?? 0)) }}
          </strong>
          <strong v-else class="is-muted">{{ $t('serviceConsole.upgrade.amountUnknown') }}</strong>
        </div>
        <p v-if="upgradeQuoteKind === 'downgrade'" class="upgrade-hint upgrade-hint--warning">
          {{ $t('serviceConsole.upgrade.downgradeNotice') }}
        </p>
        <p v-else-if="upgradeQuoteKind === 'unknown' && !upgradeQuoting" class="upgrade-hint">
          {{ $t('serviceConsole.upgrade.amountUnknownHint') }}
        </p>
      </template>
      <template v-else-if="!upgradeLoading">
        <a-empty>
          <p>{{ upgradeEmptyText }}</p>
          <a-button v-if="upgradeError" size="small" type="outline" @click="loadUpgradePreview">
            {{ $t('serviceConsole.upgrade.retry') }}
          </a-button>
        </a-empty>
      </template>
    </loading-state>
  </a-modal>
</template>
<script setup lang="ts">
import { reactive } from 'vue';

import LoadingState from '@/components/state/LoadingState.vue';

import { useServiceConsoleContext } from '../context';

const {
  selectedUpgradeOption,
  upgradeVisible,
  upgradeLoading,
  upgradeQuoting,
  upgradeSubmitting,
  upgradeError,
  upgradeOptions,
  upgradeForm,
  upgradeQuoteKind,
  upgradeQuoteAmount,
  upgradePayableAmount,
  upgradeOptionName,
  upgradeCycleOptions,
  upgradeEmptyText,
  currentConfigRows,
  upgradeSubmitBlocked,
  loadUpgradePreview,
  handleUpgradeOptionChange,
  handleUpgradeCycleChange,
  reapplyUpgradePromoCode,
  submitUpgradeOrder,
  formatMoney,
} = useServiceConsoleContext();

const selectPopups = reactive<Record<string, boolean>>({});
</script>
<style scoped lang="less">
.upgrade-current {
  margin-bottom: 24px;
}

.upgrade-current__title {
  margin-bottom: 8px;
  font-size: 14px;
  line-height: 1.5;
  color: var(--color-text-2);
}

.upgrade-current__grid {
  display: grid;
  gap: 8px 24px;
  grid-template-columns: repeat(auto-fit, minmax(160px, 1fr));
  padding: 16px 24px;
  background: var(--color-fill-2);
  border-radius: var(--border-radius-medium);
}

.upgrade-current__item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;

  span {
    font-size: 12px;
    line-height: 1.5;
    color: var(--color-text-3);
  }

  strong {
    font-size: 14px;
    line-height: 1.5;
    color: var(--color-text-1);
    word-break: break-all;
  }
}

.upgrade-option-group {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-bottom: 24px;
}

.upgrade-option {
  display: inline-flex;
  gap: 4px;
  align-items: baseline;

  em {
    font-size: 12px;
    line-height: 1.5;
    font-style: normal;
    color: var(--color-text-2);
  }
}

.upgrade-form {
  margin-bottom: 8px;
}

.upgrade-total-line {
  display: flex;
  align-items: baseline;
  justify-content: space-between;
  gap: 16px;
  padding-top: 16px;
  border-top: 1px solid var(--color-border-2);

  span {
    min-width: 0;
    overflow: hidden;
    font-size: 14px;
    line-height: 1.5;
    color: var(--color-text-2);
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  strong {
    flex: none;
    font-size: 16px;
    line-height: 1.5;
    color: var(--color-text-1);
  }

  .is-downgrade {
    color: rgb(var(--warning-6));
  }

  .is-muted {
    font-size: 14px;
    line-height: 1.5;
    color: var(--color-text-3);
  }
}

.upgrade-hint {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--color-text-2);
}

.upgrade-hint--warning {
  color: rgb(var(--warning-6));
}
</style>
