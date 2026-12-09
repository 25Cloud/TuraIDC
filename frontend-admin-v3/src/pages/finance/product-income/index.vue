<template>
  <div class="finance-product-income-page">
    <t-card :bordered="false">
      <div class="income-filter">
        <t-date-picker
          v-model="dateRange.start_date"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.productIncome.startDate')"
          @change="loadData"
        />
        <t-date-picker
          v-model="dateRange.end_date"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.productIncome.endDate')"
          @change="loadData"
        />
        <t-button class="filter-month" variant="outline" size="small" @click="resetCurrentMonth">
          <template #icon><refresh-icon /></template>
          {{ $t('finance.productIncome.thisMonth') }}
        </t-button>
      </div>
    </t-card>

    <!-- 汇总：新购与续费分开列，避免只看总额看不出增长来自哪里 -->
    <section class="income-summary">
      <t-card v-for="item in summaryCards" :key="item.key" :bordered="false" :loading="loading">
        <span>{{ item.label }}</span>
        <strong>{{ item.value }}</strong>
        <small v-if="item.hint">{{ item.hint }}</small>
      </t-card>
    </section>

    <t-card :bordered="false">
      <data-state
        :error="!!loadError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="loadError"
        :retry-text="$t('common.retry')"
        @retry="loadData"
      >
        <div class="table-scroll">
          <t-table
            row-key="product_id"
            :data="rows"
            :columns="columns"
            :loading="loading"
            hover
            table-layout="fixed"
            :sort="sort"
            @sort-change="handleSortChange"
          >
            <template #productName="{ row }">
              <div class="stack-cell">
                <strong>{{ fieldValue(row.product_name) }}</strong>
                <span>{{ fieldValue(row.product_type) }}</span>
              </div>
            </template>
            <template #newIncome="{ row }">{{ formatMoney(row.new_income) }}</template>
            <template #renewIncome="{ row }">{{ formatMoney(row.renew_income) }}</template>
            <template #totalAmount="{ row }">
              <strong>{{ formatMoney(row.total_amount) }}</strong>
            </template>
          </t-table>
          <t-empty v-if="!loading && !rows.length" :description="$t('finance.productIncome.empty')" />
        </div>
      </data-state>
    </t-card>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { RefreshIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData, TableSort } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

import type { ProductIncomeSummary, ProductIncomeSummaryRow } from '@/api/admin';
import { adminApi } from '@/api/admin';
import { t } from '@/locales';
import { fieldValue, formatMoney } from '@/utils/format';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminFinanceProductIncome' });

const loading = ref(false);
const loadError = ref('');
const rows = ref<ProductIncomeSummaryRow[]>([]);
const summary = ref<NonNullable<ProductIncomeSummary['summary']>>({});
const dateRange = reactive(currentMonthRange());
const sort = ref<TableSort>({ sortBy: 'totalAmount', descending: true });

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'productName', title: t('finance.productIncome.product'), minWidth: 260 },
  { colKey: 'newIncome', title: t('finance.productIncome.newIncome'), width: 140, sorter: true },
  { colKey: 'newQuantity', title: t('finance.productIncome.newQuantity'), width: 120 },
  { colKey: 'renewIncome', title: t('finance.productIncome.renewIncome'), width: 140, sorter: true },
  { colKey: 'renewQuantity', title: t('finance.productIncome.renewQuantity'), width: 120 },
  { colKey: 'totalAmount', title: t('finance.productIncome.totalAmount'), width: 150, sorter: true },
  { colKey: 'totalQuantity', title: t('finance.productIncome.totalQuantity'), width: 120 },
];

const summaryCards = computed(() => [
  {
    key: 'new',
    label: t('finance.productIncome.newIncome'),
    value: formatMoney(summary.value?.new_income),
    hint: t('finance.productIncome.quantityHint', { count: Number(summary.value?.new_quantity ?? 0) }),
  },
  {
    key: 'renew',
    label: t('finance.productIncome.renewIncome'),
    value: formatMoney(summary.value?.renew_income),
    hint: t('finance.productIncome.quantityHint', { count: Number(summary.value?.renew_quantity ?? 0) }),
  },
  {
    key: 'total',
    label: t('finance.productIncome.totalAmount'),
    value: formatMoney(summary.value?.total_amount),
    hint: t('finance.productIncome.quantityHint', { count: Number(summary.value?.total_quantity ?? 0) }),
  },
]);

function handleSortChange(value: TableSort) {
  sort.value = value;
  const current = Array.isArray(value) ? value[0] : value;
  const key = String(current?.sortBy || '');
  const descending = Boolean(current?.descending);
  const fieldMap: Record<string, keyof ProductIncomeSummaryRow> = {
    newIncome: 'new_income',
    renewIncome: 'renew_income',
    totalAmount: 'total_amount',
  };
  const field = fieldMap[key];
  if (!field) return;
  rows.value = [...rows.value].sort((a, b) => {
    const diff = Number(a[field] ?? 0) - Number(b[field] ?? 0);
    return descending ? -diff : diff;
  });
}

async function loadData() {
  if (!dateRange.start_date || !dateRange.end_date) {
    MessagePlugin.warning(t('finance.productIncome.rangeRequired'));
    return;
  }

  loading.value = true;
  loadError.value = '';
  try {
    const response = await adminApi.productIncome.summary({
      start_date: dateRange.start_date,
      end_date: dateRange.end_date,
    });
    rows.value = Array.isArray(response.list) ? response.list : [];
    summary.value = response.summary || {};
  } catch (error) {
    console.error('[finance/product-income] 产品收入加载失败:', error);
    rows.value = [];
    summary.value = {};
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
  } finally {
    loading.value = false;
  }
}

function resetCurrentMonth() {
  Object.assign(dateRange, currentMonthRange());
  loadData();
}

function currentMonthRange() {
  const now = new Date();
  const start = new Date(now.getFullYear(), now.getMonth(), 1);
  const end = new Date(now.getFullYear(), now.getMonth() + 1, 0);

  return {
    start_date: formatDate(start),
    end_date: formatDate(end),
  };
}

function formatDate(date: Date) {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

onMounted(() => loadData());
</script>
