<template>
  <div class="finance-revenue-ranking-page">
    <t-card :bordered="false">
      <div class="ranking-filter">
        <t-date-picker
          v-model="dateRange.start_date"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.revenueRanking.startDate')"
          @change="loadData"
        />
        <t-date-picker
          v-model="dateRange.end_date"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.revenueRanking.endDate')"
          @change="loadData"
        />
        <t-select v-model="limit" class="filter-limit" @change="loadData">
          <t-option
            v-for="item in limitOptions"
            :key="item"
            :label="$t('finance.revenueRanking.topN', { n: item })"
            :value="item"
          />
        </t-select>
        <t-button class="filter-month" variant="outline" size="small" @click="resetCurrentMonth">
          <template #icon><refresh-icon /></template>
          {{ $t('finance.revenueRanking.thisMonth') }}
        </t-button>
      </div>
    </t-card>

    <section class="ranking-summary">
      <t-card v-for="item in summaryCards" :key="item.key" :bordered="false" :loading="loading">
        <span>{{ item.label }}</span>
        <strong>{{ item.value }}</strong>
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
          <t-table row-key="user_id" :data="rows" :columns="columns" :loading="loading" hover table-layout="fixed">
            <template #rank="{ rowIndex }">{{ rowIndex + 1 }}</template>
            <template #user="{ row }">
              <div class="stack-cell">
                <button type="button" class="user-link" :disabled="!isEntityId(row.user_id)" @click="goUserDetail(row)">
                  <strong>{{ fieldValue(row.display_name) }}</strong>
                  <span>{{ fieldValue(row.email) }}</span>
                </button>
              </div>
            </template>
            <template #totalAmount="{ row }">
              <strong>{{ formatMoney(row.total_amount) }}</strong>
            </template>
            <template #lastPaidAt="{ row }">{{ formatDateTime(row.last_paid_at) }}</template>
          </t-table>
          <t-empty v-if="!loading && !rows.length" :description="$t('finance.revenueRanking.empty')" />
        </div>
      </data-state>
    </t-card>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { RefreshIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';

import type { RevenueRankingRow } from '@/api/admin';
import { adminApi } from '@/api/admin';
import { t } from '@/locales';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { goUser, isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminFinanceRevenueRanking' });

const router = useRouter();
const loading = ref(false);
const loadError = ref('');
const rows = ref<RevenueRankingRow[]>([]);
const summary = ref<NonNullable<Awaited<ReturnType<typeof adminApi.revenueRanking.list>>['summary']>>({});
const dateRange = reactive(currentMonthRange());
const limit = ref(20);
const limitOptions = [10, 20, 50, 100];

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'rank', title: t('finance.revenueRanking.rank'), width: 80 },
  { colKey: 'user', title: t('finance.revenueRanking.customer'), minWidth: 220 },
  { colKey: 'totalAmount', title: t('finance.revenueRanking.totalAmount'), width: 160 },
  { colKey: 'invoiceCount', title: t('finance.revenueRanking.invoiceCount'), width: 130 },
  { colKey: 'lastPaidAt', title: t('finance.revenueRanking.lastPaidAt'), width: 180 },
];

const summaryCards = computed(() => [
  { key: 'total', label: t('finance.revenueRanking.summaryTotal'), value: formatMoney(summary.value?.total_amount) },
  {
    key: 'invoices',
    label: t('finance.revenueRanking.summaryInvoices'),
    value: String(summary.value?.total_invoices ?? 0),
  },
  {
    key: 'customers',
    label: t('finance.revenueRanking.summaryCustomers'),
    value: String(summary.value?.customer_count ?? 0),
  },
]);

async function loadData() {
  if (!dateRange.start_date || !dateRange.end_date) {
    MessagePlugin.warning(t('finance.revenueRanking.rangeRequired'));
    return;
  }

  loading.value = true;
  loadError.value = '';
  try {
    const response = await adminApi.revenueRanking.list({
      start_date: dateRange.start_date,
      end_date: dateRange.end_date,
      limit: limit.value,
    });
    rows.value = Array.isArray(response.list) ? response.list : [];
    summary.value = response.summary || {};
  } catch (error) {
    console.error('[finance/revenue-ranking] 收入排名加载失败:', error);
    rows.value = [];
    summary.value = {};
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
    MessagePlugin.error(errorMessage(error, t('finance.revenueRanking.loadFailed')));
  } finally {
    loading.value = false;
  }
}

function resetCurrentMonth() {
  Object.assign(dateRange, currentMonthRange());
  loadData();
}

function goUserDetail(row: RevenueRankingRow) {
  goUser(router, row.user_id);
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
