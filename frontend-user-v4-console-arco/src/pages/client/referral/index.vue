<template>
  <section class="referral-page">
    <header class="client-page-heading">
      <h1>{{ $t('client.referral.title') }}</h1>
    </header>

    <a-spin style="display: block; width: 100%" :loading="loading" :tip="$t('client.referral.loading')">
      <div class="referral-stats">
        <a-card v-for="item in summaryCards" :key="item.key" class="referral-stat" :bordered="false">
          <span>{{ item.label }}</span>
          <strong :class="{ primary: item.primary }">{{ item.value }}</strong>
        </a-card>
      </div>

      <a-card class="referral-card" :bordered="false">
        <template #title>{{ $t('client.referral.linkTitle') }}</template>
        <template #extra>
          <a-tag>{{ levelName }} - {{ $t('client.referral.commissionRate') }} {{ rewardRateText }}</a-tag>
        </template>
        <div class="referral-link-row">
          <a-input
            :input-attrs="{ 'aria-label': $t('client.referral.linkTitle') }"
            :model-value="referralLink"
            readonly
          >
            <template #prefix><link-icon /></template>
          </a-input>
          <a-button @click="copyReferralLink">{{ $t('client.referral.copyLink') }}</a-button>
        </div>
        <p>
          {{
            $t('client.referral.description', {
              rate: rewardRateText,
              days: freezeDaysText,
              min: withdrawMinAmountText,
            })
          }}
        </p>
      </a-card>

      <a-card class="referral-card" :bordered="false">
        <template #title>{{ $t('client.referral.alipayTitle') }}</template>
        <template #extra>
          <a-tag :color="isAlipayBound ? 'green' : 'orange'">{{
            isAlipayBound ? $t('client.referral.alipayBound') : $t('client.referral.alipayUnbound')
          }}</a-tag>
        </template>
        <div v-if="!isAlipayBound" class="referral-empty">
          <a-empty :description="$t('client.referral.alipayBindTip')" />
          <a-button type="primary" @click="openBindDialog">{{ $t('client.referral.bindNow') }}</a-button>
        </div>
        <a-form v-else :model="withdrawForm" class="withdraw-form" layout="inline">
          <a-form-item :label="$t('client.referral.payeeAccount')">
            <span>{{ alipayAccount.real_name || '--' }} {{ alipayAccount.account || '--' }}</span>
          </a-form-item>
          <a-form-item :label="$t('client.referral.withdrawAmount')">
            <a-input
              v-model="withdrawForm.amount"
              :input-attrs="{ 'aria-label': $t('client.referral.withdrawAmount') }"
              :placeholder="$t('client.referral.withdrawAmountPlaceholder')"
            />
          </a-form-item>
          <a-form-item>
            <a-button type="primary" :loading="withdrawSubmitting" @click="submitWithdrawal">{{
              $t('client.referral.submitWithdraw')
            }}</a-button>
          </a-form-item>
        </a-form>
      </a-card>

      <a-card class="referral-card" :bordered="false">
        <a-tabs v-model:active-key="activeTab">
          <a-tab-pane key="direct" :title="$t('client.referral.inviteesTab')">
            <a-table row-key="id" :data="directReferrals" :columns="directColumns" :pagination="false">
              <template #user="{ record: row }">{{ row.display_name || row.nickname || row.email || '--' }}</template>
              <template #referred_at="{ record: row }">{{ row.referred_at || row.created_at || '--' }}</template>
              <template #consumption="{ record: row }">¥{{ money(row.customer_consumption) }}</template>
              <template #earnings="{ record: row }">¥{{ money(row.my_earnings) }}</template>
            </a-table>
          </a-tab-pane>
          <a-tab-pane key="rewards" :title="$t('client.referral.rewardsTab')">
            <a-table row-key="id" :data="rewards" :columns="rewardColumns" :pagination="false">
              <template #user="{ record: row }">{{
                row.referred_user?.display_name || row.referred_user?.nickname || row.referred_user?.email || '--'
              }}</template>
              <template #product="{ record: row }">{{
                row.invoice?.product_display_name || row.product?.display_name || row.product?.name || '--'
              }}</template>
              <template #order_type="{ record: row }">{{ row.order_type || '--' }}</template>
              <template #order_amount="{ record: row }">¥{{ money(row.order_amount) }}</template>
              <template #amount="{ record: row }"
                >¥{{ money(row.reward_amount) }}({{ Number(row.reward_rate || 0) }}%)</template
              >
              <template #status="{ record: row }">
                <a-tag :color="rewardStatus(row.status).color">{{ rewardStatus(row.status).label }}</a-tag>
              </template>
            </a-table>
          </a-tab-pane>
          <a-tab-pane key="withdrawals" :title="$t('client.referral.withdrawalsTab')">
            <a-table row-key="id" :data="withdrawals" :columns="withdrawColumns" :pagination="false">
              <template #method="{ record: row }">{{
                row.method === 'balance' ? $t('client.referral.toBalance') : $t('client.referral.alipay')
              }}</template>
              <template #amount="{ record: row }">¥{{ money(row.amount) }}</template>
              <template #account="{ record: row }">{{ row.account_name || '--' }} {{ row.account_no || '' }}</template>
              <template #status="{ record: row }">
                <a-tag :color="withdrawStatus(row.status).color">{{ withdrawStatus(row.status).label }}</a-tag>
              </template>
            </a-table>
          </a-tab-pane>
          <a-tab-pane key="logs" :title="$t('client.referral.accountLogsTab')">
            <a-table row-key="id" :data="accountLogs" :columns="logColumns" :pagination="false">
              <template #event_type="{ record: row }">{{ accountEventLabel(row.event_type) }}</template>
              <template #amount="{ record: row }">¥{{ money(row.amount) }}</template>
            </a-table>
          </a-tab-pane>
        </a-tabs>
      </a-card>
    </a-spin>

    <a-modal
      v-model:visible="bindDialogVisible"
      :title="$t('client.referral.bindDialogTitle')"
      width="min(30rem, calc(100vw - 2rem))"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('client.referral.bindDialogTitle')"
    >
      <a-form :model="bindForm" layout="vertical">
        <p class="bind-dialog-tip">{{ $t('client.referral.bindDialogTip') }}</p>
        <a-form-item :label="$t('client.referral.realName')"
          ><a-input
            v-model="bindForm.real_name"
            :input-attrs="{ 'aria-label': $t('client.referral.realName') }"
            :placeholder="$t('client.referral.realNamePlaceholder')"
        /></a-form-item>
        <a-form-item :label="$t('client.referral.alipayPhone')"
          ><a-input
            v-model="bindForm.account"
            :input-attrs="{ 'aria-label': $t('client.referral.alipayPhone') }"
            :placeholder="$t('client.referral.alipayPhonePlaceholder')"
        /></a-form-item>
        <a-form-item :label="$t('client.referral.smsCode')"
          ><a-input
            v-model="bindForm.code"
            :input-attrs="{ 'aria-label': $t('client.referral.smsCode') }"
            :placeholder="$t('client.referral.smsCodePlaceholder')"
        /></a-form-item>
        <a-form-item :label="$t('client.referral.loginPassword')"
          ><a-input
            v-model="bindForm.password"
            :input-attrs="{ 'aria-label': $t('client.referral.loginPassword') }"
            type="password"
            :placeholder="$t('client.referral.loginPasswordPlaceholder')"
        /></a-form-item>
      </a-form>
      <template #footer>
        <a-button type="outline" @click="bindDialogVisible = false">{{ $t('client.referral.cancel') }}</a-button>
        <a-button type="primary" :loading="bindSubmitting" @click="submitBindAlipay">{{
          $t('client.referral.saveBind')
        }}</a-button>
      </template>
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { IconLink as LinkIcon } from '@arco-design/web-vue/es/icon';

import { accountEventLabel, money, rewardStatus, useReferral, withdrawStatus } from '@/domains/marketing/useReferral';
import { t } from '@/locales';

const {
  loading,
  activeTab,
  rewards,
  accountLogs,
  withdrawals,
  directReferrals,
  alipayAccount,
  withdrawForm,
  bindForm,
  bindDialogVisible,
  withdrawSubmitting,
  bindSubmitting,
  withdrawMinAmountText,
  rewardRateText,
  freezeDaysText,
  levelName,
  isAlipayBound,
  referralLink,
  summaryCards,
  copyReferralLink,
  openBindDialog,
  submitBindAlipay,
  submitWithdrawal,
} = useReferral();

const rewardColumns: TableColumnData[] = [
  { dataIndex: 'rewarded_at', title: t('referral.time'), minWidth: 192 },
  { dataIndex: 'user', slotName: 'user', title: t('referral.sourceUser'), minWidth: 160 },
  { dataIndex: 'product', slotName: 'product', title: t('referral.product'), minWidth: 224 },
  { dataIndex: 'order_type', slotName: 'order_type', title: t('referral.orderType'), width: 128 },
  { dataIndex: 'order_amount', slotName: 'order_amount', title: t('referral.orderAmount'), width: 128 },
  { dataIndex: 'amount', slotName: 'amount', title: t('referral.rewardAmount'), width: 128 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 128 },
];
const directColumns: TableColumnData[] = [
  { dataIndex: 'user', slotName: 'user', title: t('referral.user'), minWidth: 160 },
  { dataIndex: 'email', title: t('referral.email'), minWidth: 224 },
  { dataIndex: 'referred_at', slotName: 'referred_at', title: t('referral.referredAt'), minWidth: 192 },
  { dataIndex: 'consumption', slotName: 'consumption', title: t('referral.customerConsumption'), width: 128 },
  { dataIndex: 'earnings', slotName: 'earnings', title: t('referral.earnings'), width: 128 },
];
const withdrawColumns: TableColumnData[] = [
  { dataIndex: 'created_at', title: t('referral.time'), minWidth: 192 },
  { dataIndex: 'method', slotName: 'method', title: t('referral.withdrawMethod'), width: 128 },
  { dataIndex: 'amount', slotName: 'amount', title: t('referral.withdrawAmount'), width: 128 },
  { dataIndex: 'account', slotName: 'account', title: t('referral.account'), minWidth: 224 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 128 },
];
const logColumns: TableColumnData[] = [
  { dataIndex: 'created_at', title: t('referral.time'), minWidth: 192 },
  { dataIndex: 'event_type', slotName: 'event_type', title: t('referral.event'), width: 144 },
  { dataIndex: 'amount', slotName: 'amount', title: t('referral.changeAmount'), width: 144 },
  { dataIndex: 'remark', title: t('referral.remark'), minWidth: 224 },
];
</script>
<style scoped lang="less">
.referral-page {
  display: flex;
  flex-direction: column;
  gap: var(--fs-content-inset);
}

.referral-stats {
  display: grid;
  grid-template-columns: repeat(6, minmax(0, 1fr));
  gap: 12px;
}

.referral-stat {
  span {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }

  strong {
    display: block;
    margin-top: 8px;
    color: var(--color-text-1);
    font-size: 20px;
    line-height: 1.5;

    &.primary {
      color: rgb(var(--primary-6));
    }
  }
}

.referral-link-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;
  gap: 12px;
  align-items: center;
}

.referral-card p {
  margin: 12px 0 0;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.bind-dialog-tip {
  margin: 0 0 12px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.referral-empty {
  display: flex;
  flex-direction: column;
  gap: 16px;
  align-items: center;
}

@media (width <= 80rem) {
  .referral-stats {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

@media (width < 48rem) {
  .referral-stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (width < @screen-sm-rem) {
  .referral-stats,
  .referral-link-row {
    grid-template-columns: 1fr;
  }
}
</style>
