<template>
  <finance-record-list
    v-slot="{ mobile }"
    class="client-payments"
    :records="records"
    :title="$t('client.dashboard.quickPaymentRecords')"
    :quick-filters="quickFilters"
    :search-placeholder="$t('client.payments.searchPlaceholder')"
    :status-placeholder="$t('client.payments.allStatusPlaceholder')"
    :type-placeholder="$t('client.payments.allGatewayPlaceholder')"
    :statuses="PAYMENT_STATUS_OPTIONS"
    :types="paymentGatewayOptions"
    :empty-text="$t('client.payments.empty')"
  >
    <a-table
      v-if="!mobile"
      class="record-table"
      row-key="id"
      :data="list"
      :columns="columns"
      :pagination="false"
      hoverable
    >
      <template #payment="{ record: row }">
        <div class="stack-cell">
          <div>
            {{ $t('client.payments.merchantLabel') }}
            <router-link class="record-link" :to="`/client/payments/${row.id}`">{{
              row.payment_no || '--'
            }}</router-link>
          </div>
          <span>{{ $t('client.payments.thirdPartyLabel') }}{{ row.trade_no || '--' }}</span>
        </div>
      </template>
      <template #gateway="{ record: row }">{{ gatewayDisplay(row) }}</template>
      <template #amount="{ record: row }">
        <span class="record-money">¥{{ formatMoney(row.amount) }}</span>
      </template>
      <template #status="{ record: row }">
        <status-tag :status-map="PAYMENT_STATUS_MAP" :status="Number(row.status)" />
      </template>
      <template #invoice="{ record: row }">
        <router-link v-if="(row.invoice_id ?? 0) > 0" class="record-link" :to="`/client/invoices/${row.invoice_id}`">
          {{ row.invoice_no || '--' }}
        </router-link>
        <span v-else>{{ row.invoice_no || '--' }}</span>
      </template>
      <template #time="{ record: row }">{{ row.paid_at || row.created_at || '--' }}</template>
      <template #operation="{ record: row }">
        <a-button size="small" type="text" @click="router.push(`/client/payments/${row.id}`)">
          {{ $t('client.payments.view') }}
        </a-button>
      </template>
    </a-table>

    <div v-else class="record-mobile-list">
      <article
        v-for="row in list"
        :key="row.id"
        class="record-mobile-card"
        @click="router.push(`/client/payments/${row.id}`)"
      >
        <div class="record-mobile-card__head">
          <router-link class="record-link" :to="`/client/payments/${row.id}`" @click.stop>{{
            row.payment_no || '--'
          }}</router-link>
          <status-tag :status-map="PAYMENT_STATUS_MAP" :status="Number(row.status)" />
        </div>
        <div class="payment-mobile-summary">
          <span>{{ gatewayDisplay(row) }}</span>
          <span class="record-money">¥{{ formatMoney(row.amount) }}</span>
        </div>
        <div class="record-mobile-card__meta">
          <span
            >{{ $t('client.payments.thirdPartyLabel')
            }}{{ row.trade_no || $t('client.payments.waitingCallback') }}</span
          >
          <span>{{ row.paid_at || row.created_at || '--' }}</span>
          <div v-if="row.invoice_id || row.invoice_no" class="payment-mobile-invoice">
            <span>{{ $t('paymentDetail.relatedInvoice') }}</span>
            <router-link
              v-if="(row.invoice_id ?? 0) > 0"
              class="record-link"
              :to="`/client/invoices/${row.invoice_id}`"
              @click.stop
            >
              {{ row.invoice_no || '--' }}
            </router-link>
            <span v-else>{{ row.invoice_no }}</span>
          </div>
        </div>
      </article>
    </div>
  </finance-record-list>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { PAYMENT_STATUS_MAP } from '@shared/statusConfig';
import { computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';

import clientApi from '@/api/client';
import StatusTag from '@/components/state/StatusTag.vue';
import { useFinanceList } from '@/domains/finance/useFinanceList';
import {
  formatMoney,
  gatewayDisplay,
  PAYMENT_STATUS_OPTIONS,
  paymentGatewayOptions,
} from '@/domains/finance/useRecords';
import { t } from '@/locales';

import FinanceRecordList from '../FinanceRecordList.vue';

const router = useRouter();
const records = useFinanceList(clientApi.payments, t('finance.messages.paymentRecordsLoadFailed'));
const { list } = records;
onMounted(records.loadList);

const quickFilters = computed(
  () =>
    [
      { key: 'all', label: t('client.payments.all') },
      { key: 'week', label: t('client.payments.last7Days') },
      { key: 'month', label: t('client.payments.thisMonth') },
      { key: 'pending', label: t('client.payments.pending') },
    ] as const,
);

const columns = computed<TableColumnData[]>(() => [
  { dataIndex: 'payment', slotName: 'payment', title: t('client.payments.orderNo'), minWidth: 220 },
  { dataIndex: 'gateway', slotName: 'gateway', title: t('client.payments.gateway'), width: 120 },
  { dataIndex: 'amount', slotName: 'amount', title: t('client.payments.amount'), width: 136, align: 'right' },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 112 },
  { dataIndex: 'invoice', slotName: 'invoice', title: t('paymentDetail.relatedInvoice'), minWidth: 160 },
  { dataIndex: 'time', slotName: 'time', title: t('common.time'), minWidth: 144 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    width: 96,
    fixed: 'right',
    align: 'right',
  },
]);
</script>
<style scoped lang="less">
.record-mobile-card .record-link {
  min-width: 0;
  min-height: 44px;
  align-content: center;
}

.payment-mobile-summary {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;

  .record-money {
    text-align: right;
  }
}

.payment-mobile-invoice {
  display: flex;
  flex-wrap: wrap;
  gap: 0 8px;
  align-items: center;
}
</style>
