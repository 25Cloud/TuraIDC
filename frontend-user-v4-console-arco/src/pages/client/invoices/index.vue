<template>
  <finance-record-list
    v-slot="{ mobile }"
    class="client-invoices"
    :records="records"
    :title="$t('client.invoiceDetail.invoiceRecords')"
    :quick-filters="quickFilters"
    :search-placeholder="$t('client.invoices.searchPlaceholder')"
    :status-placeholder="$t('client.invoices.allStatusPlaceholder')"
    :type-placeholder="$t('client.invoices.allTypePlaceholder')"
    :statuses="INVOICE_STATUS_OPTIONS"
    :types="INVOICE_TYPE_OPTIONS"
    :empty-text="$t('client.invoices.empty')"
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
      <template #invoice="{ record: row }">
        <div class="stack-cell">
          <router-link class="record-link" :to="`/client/invoices/${row.id}`">{{ resolveInvoiceNo(row) }}</router-link>
          <span>{{ row.type_label || '--' }}</span>
        </div>
      </template>
      <template #amount="{ record: row }">
        <span class="record-money">¥{{ formatMoney(row.amount) }}</span>
      </template>
      <template #paid="{ record: row }">
        <span class="record-money">¥{{ formatMoney(row.paid_amount) }}</span>
      </template>
      <template #related_refs="{ record: row }">
        <div v-if="row.order || isRechargeInvoice(row)" class="stack-cell">
          <div v-if="row.order" class="related-ref-line">
            {{ $t('client.invoices.orderLabel') }}
            <router-link v-if="row.order.id" class="record-link" :to="`/client/orders/${row.order.id}`">
              {{ invoiceOrderNo(row) }}
            </router-link>
            <span v-else>{{ invoiceOrderNo(row) }}</span>
            <status-tag :status-map="ORDER_STATUS_MAP" :status="Number(row.order.status)" size="small" />
          </div>
          <div v-if="isRechargeInvoice(row)" class="related-ref-line">
            {{ $t('client.invoices.rechargeLabel') }}
            <router-link
              v-if="row.payment_summary?.id"
              class="record-link"
              :to="`/client/payments/${row.payment_summary.id}`"
            >
              {{ rechargePaymentNo(row) }}
            </router-link>
            <span v-else>{{ rechargePaymentNo(row) }}</span>
            <status-tag
              v-if="row.payment_summary"
              :status-map="PAYMENT_STATUS_MAP"
              :status="Number(row.payment_summary.status)"
              size="small"
            />
          </div>
        </div>
        <span v-else>--</span>
      </template>
      <template #status="{ record: row }">
        <status-tag :status-map="INVOICE_STATUS_MAP" :status="Number(row.status)" />
      </template>
      <template #created_at="{ record: row }">{{ row.created_at || '--' }}</template>
      <template #operation="{ record: row }">
        <a-space>
          <a-button size="small" type="text" @click="goToDetail(row)">
            {{ $t('client.invoices.view') }}
          </a-button>
          <a-button v-if="isPayableInvoice(row)" size="small" type="outline" @click="goToPay(row)">
            {{ $t('client.invoices.goPay') }}
          </a-button>
        </a-space>
      </template>
    </a-table>

    <div v-else class="record-mobile-list">
      <article v-for="row in list" :key="row.id" class="record-mobile-card">
        <div class="record-mobile-card__head">
          <router-link class="record-link" :to="`/client/invoices/${row.id}`">{{ resolveInvoiceNo(row) }}</router-link>
          <status-tag :status-map="INVOICE_STATUS_MAP" :status="Number(row.status)" />
        </div>

        <div class="stack-cell">
          <strong>{{ row.type_label || '--' }}</strong>
          <span>{{ $t('client.invoices.amountLabel') }}¥{{ formatMoney(row.amount) }}</span>
          <span>{{ $t('client.invoices.paidLabel') }}¥{{ formatMoney(row.paid_amount) }}</span>
        </div>

        <div class="record-mobile-card__meta">
          <div v-if="row.order">
            {{ $t('client.invoices.orderPrefix') }}
            <router-link v-if="row.order.id" class="record-link" :to="`/client/orders/${row.order.id}`">{{
              invoiceOrderNo(row)
            }}</router-link>
            <span v-else>{{ invoiceOrderNo(row) }}</span>
          </div>
          <div v-if="isRechargeInvoice(row)">
            {{ $t('client.invoices.rechargePrefix') }}
            <router-link
              v-if="row.payment_summary?.id"
              class="record-link"
              :to="`/client/payments/${row.payment_summary.id}`"
            >
              {{ rechargePaymentNo(row) }}
            </router-link>
            <span v-else>{{ rechargePaymentNo(row) }}</span>
          </div>
          <span>{{ row.created_at || '--' }}</span>
        </div>

        <div class="record-mobile-card__actions">
          <a-button size="small" type="text" @click="goToDetail(row)">
            {{ $t('client.invoices.view') }}
          </a-button>
          <a-button v-if="isPayableInvoice(row)" size="small" type="outline" @click="goToPay(row)">
            {{ $t('client.invoices.goPay') }}
          </a-button>
        </div>
      </article>
    </div>
  </finance-record-list>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { INVOICE_STATUS_MAP, ORDER_STATUS_MAP, PAYMENT_STATUS_MAP } from '@turaidc/shared/statusConfig';
import { useRouter } from 'vue-router';

import StatusTag from '@/components/state/StatusTag.vue';
import {
  formatMoney,
  INVOICE_STATUS_OPTIONS,
  INVOICE_TYPE_OPTIONS,
  isPayableInvoice,
  resolveInvoiceNo,
  useInvoiceList,
} from '@/domains/finance/useInvoices';
import { t } from '@/locales';
import type { InvoiceRecord } from '@/types/client';

import FinanceRecordList from '../FinanceRecordList.vue';

const router = useRouter();

const { records, goToPay } = useInvoiceList();
const { list } = records;

const quickFilters = [
  { key: 'all', label: t('client.services.all') },
  { key: 'week', label: t('client.invoices.last7Days') },
  { key: 'month', label: t('client.invoices.thisMonth') },
  { key: 'pending', label: t('client.invoices.pending') },
] as const;

function goToDetail(row: InvoiceRecord) {
  router.push(`/client/invoices/${row.id}`);
}

const columns: TableColumnData[] = [
  { dataIndex: 'invoice', slotName: 'invoice', title: t('client.invoiceDetail.invoiceNo'), minWidth: 192 },
  {
    dataIndex: 'amount',
    slotName: 'amount',
    title: t('client.invoiceDetail.invoiceAmount'),
    width: 124,
    align: 'right',
  },
  { dataIndex: 'paid', slotName: 'paid', title: t('client.invoiceDetail.paidAmount'), width: 124, align: 'right' },
  { dataIndex: 'related_refs', slotName: 'related_refs', title: t('client.invoices.relatedRefs'), minWidth: 224 },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 112 },
  { dataIndex: 'created_at', slotName: 'created_at', title: t('common.createdAt'), minWidth: 148 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    width: 160,
    fixed: 'right',
    align: 'right',
  },
];

function invoiceOrderNo(row: InvoiceRecord) {
  return String(row.order?.order_no || '--');
}

function isRechargeInvoice(row: InvoiceRecord) {
  return String(row.type || '').trim() === 'recharge';
}

function rechargePaymentNo(row: InvoiceRecord) {
  return String(row.payment_summary?.payment_no || '--');
}
</script>
<style scoped lang="less">
.related-ref-line {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px;
}
</style>
