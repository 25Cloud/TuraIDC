<template>
  <finance-record-list
    v-slot="{ mobile }"
    class="client-orders"
    :records="records"
    :title="$t('client.orderDetail.orderRecords')"
    :quick-filters="quickFilters"
    :search-placeholder="$t('orders.searchPlaceholder')"
    :status-placeholder="$t('orders.allStatusPlaceholder')"
    :type-placeholder="$t('orders.allTypePlaceholder')"
    :statuses="ORDER_STATUS_OPTIONS"
    :types="ORDER_TYPE_OPTIONS"
    :empty-text="$t('orders.emptyOrders')"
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
      <template #order="{ record: row }">
        <div class="stack-cell">
          <router-link class="record-link" :to="`/client/orders/${row.id}`">{{ row.order_no || '--' }}</router-link>
          <span>{{ row.type_label || '--' }}</span>
        </div>
      </template>
      <template #product="{ record: row }">
        <div class="stack-cell">
          <strong>{{ orderProductDisplay(row) }}</strong>
          <span v-if="row.service_name">{{ row.service_name }}</span>
        </div>
      </template>
      <template #amount="{ record: row }">
        <span class="record-money">¥{{ formatMoney(row.amount) }}</span>
      </template>
      <template #status="{ record: row }">
        <status-tag :status-map="ORDER_STATUS_MAP" :status="Number(row.status)" />
      </template>
      <template #invoice_ref="{ record: row }">
        <div v-if="row.invoice" class="stack-cell">
          <router-link v-if="invoicePayId(row)" class="record-link" :to="`/client/invoices/${invoicePayId(row)}`">
            {{ row.invoice.invoice_no || '--' }}
          </router-link>
          <span v-else>{{ row.invoice.invoice_no || '--' }}</span>
          <status-tag :status-map="INVOICE_STATUS_MAP" :status="Number(row.invoice.status)" size="small" />
        </div>
        <span v-else>--</span>
      </template>
      <template #created_at="{ record: row }">{{ row.created_at || '--' }}</template>
      <template #operation="{ record: row }">
        <a-space>
          <a-button size="small" type="text" @click="router.push(`/client/orders/${row.id}`)">
            {{ t('pages.listBase.detail') }}
          </a-button>
          <a-button v-if="canPayOrder(row)" size="small" type="outline" @click="goPayOrder(row)">
            {{ t('client.invoices.goPay') }}
          </a-button>
          <a-button
            v-if="Number(row.status) === 0"
            size="small"
            status="danger"
            type="text"
            :loading="canceling"
            @click="cancelOrder(row)"
          >
            {{ t('common.cancel') }}
          </a-button>
        </a-space>
      </template>
    </a-table>

    <div v-else class="record-mobile-list">
      <article
        v-for="row in list"
        :key="row.id"
        class="record-mobile-card"
        @click="router.push(`/client/orders/${row.id}`)"
      >
        <div class="record-mobile-card__head">
          <router-link class="record-link" :to="`/client/orders/${row.id}`" @click.stop>{{
            row.order_no || '--'
          }}</router-link>
          <status-tag :status-map="ORDER_STATUS_MAP" :status="Number(row.status)" />
        </div>
        <div class="stack-cell">
          <strong>{{ orderProductDisplay(row) }}</strong>
          <span>{{ row.type_label || '--' }}</span>
          <span v-if="row.service_name">{{ row.service_name }}</span>
          <span class="record-money">¥{{ formatMoney(row.amount) }}</span>
        </div>
        <div class="record-mobile-card__meta">
          <div v-if="row.invoice">
            {{ $t('orders.invoice') }}
            <router-link
              v-if="invoicePayId(row)"
              class="record-link"
              :to="`/client/invoices/${invoicePayId(row)}`"
              @click.stop
            >
              {{ row.invoice.invoice_no || '--' }}
            </router-link>
            <span v-else>{{ row.invoice.invoice_no || '--' }}</span>
          </div>
          <span>{{ row.created_at || '--' }}</span>
        </div>
        <div class="record-mobile-card__actions">
          <a-button size="small" type="text" @click.stop="router.push(`/client/orders/${row.id}`)">
            {{ t('pages.listBase.detail') }}
          </a-button>
          <a-button v-if="canPayOrder(row)" size="small" type="outline" @click.stop="goPayOrder(row)">
            {{ t('client.invoices.goPay') }}
          </a-button>
          <a-button
            v-if="Number(row.status) === 0"
            size="small"
            status="danger"
            type="text"
            :loading="canceling"
            @click.stop="cancelOrder(row)"
          >
            {{ t('common.cancel') }}
          </a-button>
        </div>
      </article>
    </div>
  </finance-record-list>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { INVOICE_STATUS_MAP, ORDER_STATUS_MAP } from '@turaidc/shared/statusConfig';
import { useRouter } from 'vue-router';

import StatusTag from '@/components/state/StatusTag.vue';
import {
  formatMoney,
  ORDER_STATUS_OPTIONS,
  ORDER_TYPE_OPTIONS,
  orderProductDisplay,
  useOrderList,
} from '@/domains/finance/useOrders';
import { t } from '@/locales';
import type { OrderRecord } from '@/types/client';

import FinanceRecordList from '../FinanceRecordList.vue';

const router = useRouter();

const { records, canceling, cancelOrder } = useOrderList();
const { list } = records;

function invoicePayId(row: OrderRecord) {
  const id = Number(row.invoice?.id || row.invoice_id);
  return Number.isSafeInteger(id) && id > 0 ? id : 0;
}

function canPayOrder(row: OrderRecord) {
  return Number(row.status) === 0 && invoicePayId(row) > 0;
}

function goPayOrder(row: OrderRecord) {
  if (canPayOrder(row)) void router.push(`/client/invoices/${invoicePayId(row)}/pay`);
}

const quickFilters = [
  { key: 'all', label: t('orders.filterAll') },
  { key: 'week', label: t('orders.filterLast7Days') },
  { key: 'month', label: t('orders.filterThisMonth') },
  { key: 'pending', label: t('orders.statusPending') },
] as const;

const columns: TableColumnData[] = [
  { dataIndex: 'order', slotName: 'order', title: t('orders.orderNo'), minWidth: 192 },
  { dataIndex: 'product', slotName: 'product', title: t('orders.productService'), minWidth: 192 },
  { dataIndex: 'amount', slotName: 'amount', title: t('orders.amount'), width: 124, align: 'right' },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 112 },
  { dataIndex: 'invoice_ref', slotName: 'invoice_ref', title: t('orders.relatedInvoice'), minWidth: 192 },
  { dataIndex: 'created_at', slotName: 'created_at', title: t('orders.createdAt'), minWidth: 148 },
  {
    dataIndex: 'operation',
    slotName: 'operation',
    title: t('common.action'),
    width: 200,
    fixed: 'right',
    align: 'right',
  },
];
</script>
