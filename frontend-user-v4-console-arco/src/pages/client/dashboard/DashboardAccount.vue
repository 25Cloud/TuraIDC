<template>
  <section class="dashboard-panel dashboard-account" :aria-label="t('client.dashboard.accountOverview')">
    <div class="account-card__user">
      <a-avatar
        class="account-card__avatar"
        :image-url="avatarImage"
        :size="44"
        aria-hidden="true"
        @error="avatarLoadFailed = true"
      >
        {{ avatarText }}
      </a-avatar>
      <div class="account-card__main">
        <div class="account-card__identity">
          <router-link to="/client/profile">{{ displayName }}</router-link>
          <span>ID: {{ accountId || '--' }}</span>
        </div>
        <div class="account-card__tags">
          <a-tag :color="isVerified ? 'green' : 'orange'" bordered>{{
            isVerified ? t('client.dashboard.verified') : t('client.dashboard.unverified')
          }}</a-tag>
          <a-tag :color="isPhoneBound ? 'green' : 'gray'" bordered>{{
            isPhoneBound ? t('client.dashboard.phoneBound') : t('client.dashboard.phoneUnbound')
          }}</a-tag>
          <a-tag :color="isEmailBound ? 'green' : 'gray'" bordered>{{
            isEmailBound ? t('client.dashboard.emailBound') : t('client.dashboard.emailUnbound')
          }}</a-tag>
          <a-tag v-if="agentGroupName" color="orange" bordered>{{ agentGroupName }}</a-tag>
        </div>
      </div>
    </div>

    <div v-if="financeState === 'error'" class="dashboard-retry dashboard-retry--inline">
      <span role="alert">{{ t('client.dashboard.loadFailed') }}</span>
      <a-button type="text" @click="emit('retry')">{{ t('result.serverError.reload') }}</a-button>
    </div>

    <div class="account-metrics">
      <dl class="account-metric account-metric--featured account-metric--balance">
        <dt>
          <span>{{ t('client.dashboard.accountBalance') }}</span>
          <span class="account-card__links">
            <router-link class="dashboard-text-link" to="/client/orders">
              {{ t('client.orderDetail.orderRecords') }}
            </router-link>
            <router-link class="dashboard-text-link" to="/client/payments">
              {{ t('client.dashboard.rechargeRecords') }}
            </router-link>
            <router-link class="dashboard-text-link" to="/client/invoices">
              {{ t('client.dashboard.quickInvoiceRecords') }}
            </router-link>
          </span>
        </dt>
        <dd>
          <span class="account-metric__amount">
            <template v-if="balanceHidden">
              <strong aria-hidden="true">&bull;&bull;&bull;&bull;</strong>
              <span class="account-balance__sr-only">{{ t('client.dashboard.balanceHidden') }}</span>
            </template>
            <template v-else>
              <strong>{{ financeAmount(financeSummary.cash_balance) }}</strong>
              <span>{{ t('client.dashboard.currencyUnit') }}</span>
            </template>
          </span>
          <button
            v-if="accountId"
            type="button"
            class="account-balance__toggle"
            :aria-label="balanceToggleLabel"
            :title="balanceToggleLabel"
            @click="toggleBalance"
          >
            <icon-eye-invisible v-if="balanceHidden" aria-hidden="true" />
            <icon-eye v-else aria-hidden="true" />
          </button>
          <router-link class="dashboard-text-link account-balance__recharge" to="/client/recharge">
            {{ t('client.dashboard.onlineRecharge') }}
          </router-link>
        </dd>
      </dl>

      <dl class="account-metric account-metric--featured">
        <dt>{{ t('client.dashboard.monthlySpend') }}</dt>
        <dd>
          <span class="account-metric__amount">
            <strong>{{ financeAmount(financeSummary.invoice_payment_out) }}</strong>
            <span>{{ t('client.dashboard.currencyUnit') }}</span>
          </span>
          <router-link class="dashboard-text-link" to="/client/payments">
            {{ t('client.dashboard.spendDetails') }}
          </router-link>
        </dd>
      </dl>

      <div class="account-week">
        <div>{{ t('client.dashboard.weekTrend') }}</div>
        <div v-if="balanceLogsState === 'error'" class="dashboard-retry dashboard-retry--inline">
          <span :role="financeState === 'error' ? undefined : 'alert'">{{ t('client.dashboard.loadFailed') }}</span>
          <a-button v-if="financeState !== 'error'" type="text" @click="emit('retry')">
            {{ t('result.serverError.reload') }}
          </a-button>
        </div>
        <span v-else-if="balanceLogsState === 'loading'" class="account-week__status" role="status">
          {{ t('common.loading') }}
        </span>
        <div v-else-if="weekBars.length" class="account-week__chart" role="img" :aria-label="weekChartLabel">
          <span
            v-for="bar in weekBars"
            :key="bar.column"
            class="account-week__bar"
            :style="{ gridColumn: bar.column, height: bar.height }"
            :title="bar.label"
            aria-hidden="true"
          ></span>
        </div>
        <span v-else class="account-week__status">{{ t('client.dashboard.emptyDailySpend') }}</span>
      </div>

      <dl class="account-metric account-metric--bottom">
        <dt>{{ t('client.dashboard.monthlyRecharge') }}</dt>
        <dd>
          <span class="account-metric__amount">
            <strong>{{ financeAmount(financeSummary.recharge_in) }}</strong>
            <span>{{ t('client.dashboard.currencyUnit') }}</span>
          </span>
        </dd>
      </dl>

      <dl class="account-metric account-metric--bottom">
        <dt>{{ t('client.dashboard.availableCoupons') }}</dt>
        <dd>
          <span class="account-metric__amount">
            <strong>{{ Number(couponSummary.available || 0) }}</strong>
            <span>{{ t('client.dashboard.couponUnit') }}</span>
          </span>
          <span class="account-metric__note">
            {{ t('client.dashboard.couponTotalNote', { count: Number(couponSummary.total || 0) }) }}
          </span>
        </dd>
      </dl>
    </div>
  </section>
</template>
<script setup lang="ts">
import { IconEye, IconEyeInvisible } from '@arco-design/web-vue/es/icon';
import { computed, ref, watch } from 'vue';

import { useBalanceVisibility } from '@/domains/finance/useBalanceVisibility';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type { CouponSummary, FinanceLedgerSummary } from '@/types/client';
import { formatMoney } from '@/utils/format';

type LoadState = 'loading' | 'ready' | 'error';

const props = defineProps<{
  displayName: string;
  financeState: LoadState;
  financeSummary: FinanceLedgerSummary;
  couponSummary: CouponSummary;
  dailyExpenseData: { date: string; amount: number }[];
  balanceLogsState: LoadState;
}>();

const emit = defineEmits<{ retry: [] }>();

const userStore = useUserStore();
const userInfo = computed(() => userStore.info);
const { accountId, balanceHidden, toggleBalance } = useBalanceVisibility();
const avatarText = computed(() => Array.from(props.displayName)[0] || t('client.dashboard.avatarFallbackLetter'));
const avatarUrl = computed(() => String(userInfo.value.avatar || '').trim());
const avatarLoadFailed = ref(false);
const avatarImage = computed(() => (avatarLoadFailed.value ? undefined : avatarUrl.value || undefined));
watch([accountId, avatarUrl], () => {
  avatarLoadFailed.value = false;
});

const isVerified = computed(() => Number(userInfo.value.is_verified || 0) === 1);
const isPhoneBound = computed(() => Boolean(String(userInfo.value.phone || '').trim()));
const isEmailBound = computed(() => Boolean(String(userInfo.value.email || '').trim()));
const agentGroupName = computed(() =>
  String(userInfo.value.agent_group?.name || userInfo.value.agent_group_name || ''),
);

const balanceToggleLabel = computed(() =>
  balanceHidden.value ? t('client.dashboard.showBalance') : t('client.dashboard.hideBalance'),
);

function financeAmount(value: unknown) {
  return props.financeState === 'ready' ? formatMoney(value) : '--';
}

const weekBars = computed(() => {
  if (props.balanceLogsState !== 'ready') return [];

  const max = Math.max(0, ...props.dailyExpenseData.map(({ amount }) => amount));
  if (max === 0) return [];

  return props.dailyExpenseData.map(({ date, amount }, index) => ({
    column: index + 1,
    height: amount === 0 ? '0' : `max(2px, ${(amount / max) * 100}%)`,
    label: t('client.dashboard.dailyBarAria', { label: date.slice(5), amount: formatMoney(amount) }),
  }));
});
const weekChartLabel = computed(() =>
  [t('client.dashboard.last7DaysAria'), ...weekBars.value.map(({ label }) => label)].join('; '),
);
</script>
<style scoped lang="less">
.dashboard-panel.dashboard-account {
  box-sizing: border-box;
  min-height: 324px;
  padding: var(--dashboard-panel-inset);
  border-radius: 0;
}

.account-card__user {
  display: flex;
  gap: 16px;
  align-items: center;
}

.account-card__avatar {
  flex: none;
  overflow: hidden;
  color: var(--fs-nav-on-accent);
  background: var(--fs-nav-avatar);
  font-size: 20px;

  :deep(img) {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}

.account-card__main {
  flex: 1;
  min-width: 0;
}

.account-card__identity {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 8px;
  color: var(--fs-nav-secondary);
  overflow-wrap: anywhere;

  a {
    display: inline-flex;
    align-items: center;
    color: var(--fs-nav-ink);
    font-size: 14px;
    font-weight: 500;
    line-height: 22px;
    text-decoration: none;

    &:hover {
      color: var(--fs-nav-accent);
    }
  }
}

.account-card__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 6px;
  margin-top: 4px;

  :deep(.arco-tag) {
    height: auto;
    min-height: 18px;
    max-width: 100%;
    padding: 0 4px;
    border-radius: 2px;
    background: transparent;
    font: 400 12px / 16px var(--fs-nav-font);
    white-space: normal;
    overflow-wrap: anywhere;
  }
}

.account-metrics {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 18px 16px;
  margin-top: 16px;
}

.account-metric {
  min-width: 0;
  margin: 0;
  overflow-wrap: anywhere;

  dt,
  dd {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    gap: 0 8px;
    margin: 0;
  }

  dd {
    font-variant-numeric: tabular-nums;
  }

  strong {
    margin-inline-end: 4px;
    color: var(--fs-nav-ink);
    font-size: 14px;
    font-weight: 500;
    line-height: 22px;
  }
}

.account-metric--featured strong {
  font-size: 22px;
  line-height: 32px;
}

.account-metric--balance {
  grid-column: 1 / -1;

  dt {
    justify-content: space-between;
  }

  dd {
    align-items: center;
  }
}

.account-metric--bottom {
  padding-top: 12px;
  border-top: 1px solid var(--fs-nav-rule);
}

.account-metric__note,
.account-metric__amount > span,
.account-week__status {
  color: var(--fs-nav-secondary);
}

.account-balance__toggle {
  display: inline-grid;
  flex: none;
  place-items: center;
  width: 32px;
  height: 32px;
  padding: 0;
  border: 0;
  background: transparent;
  color: var(--fs-nav-secondary);
  font-size: 16px;
  cursor: pointer;

  &:hover {
    color: var(--fs-nav-accent);
    background: var(--fs-nav-hover);
  }
}

.account-balance__sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip-path: inset(50%);
  white-space: nowrap;
}

.account-card__links {
  display: flex;
  flex-wrap: wrap;
  gap: 0 16px;
}

.dashboard-text-link {
  display: inline-flex;
  align-items: center;
  max-width: 100%;
  color: var(--fs-nav-accent);
  text-decoration: none;
  overflow-wrap: anywhere;

  &:hover {
    color: var(--fs-nav-accent-hover);
    text-decoration: underline;
  }
}

.account-balance__recharge {
  font-size: 14px;
  line-height: 22px;
}

.account-week {
  min-width: 0;
  overflow-wrap: anywhere;
}

.account-week__chart {
  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  grid-template-rows: minmax(0, 1fr);
  align-items: end;
  gap: 3px;
  width: 100%;
  height: 26px;
  margin-top: 4px;
  border-bottom: 1px solid var(--fs-nav-rule);
}

.account-week__bar {
  grid-row: 1;
  background: var(--fs-nav-accent);
}

.dashboard-retry--inline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0 8px;
  margin-top: 4px;
  color: var(--fs-nav-secondary);

  .arco-btn {
    max-width: 100%;
    height: auto;
    min-height: 32px;
    white-space: normal;
    overflow-wrap: anywhere;
  }
}

.dashboard-account :is(a, button):focus-visible {
  outline: 2px solid var(--fs-nav-accent);
  outline-offset: 2px;
}

@media (width <= 768px) {
  .account-card__identity a,
  .dashboard-text-link,
  .dashboard-retry--inline .arco-btn {
    min-height: 44px;
  }

  .account-balance__toggle {
    width: 44px;
    height: 44px;
  }
}
</style>
