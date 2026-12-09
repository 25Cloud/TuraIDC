<template>
  <div class="finance-annual-revenue-page">
    <t-card :bordered="false">
      <div class="annual-filter">
        <t-select v-model="year" class="filter-year" @change="loadData">
          <t-option v-for="item in yearOptions" :key="item" :label="String(item)" :value="item" />
        </t-select>
      </div>
    </t-card>

    <section class="annual-summary">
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
        <div ref="chartRef" class="annual-chart" />
        <div class="table-scroll">
          <t-table row-key="month" :data="rows" :columns="columns" :loading="loading" hover table-layout="fixed">
            <template #amount="{ row }">{{ formatMoney(row.amount) }}</template>
          </t-table>
        </div>
      </data-state>
    </t-card>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { LineChart } from 'echarts/charts';
import { GridComponent, TooltipComponent } from 'echarts/components';
import * as echarts from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import type { AnnualRevenueMonthRow } from '@/api/admin';
import { adminApi } from '@/api/admin';
import { t } from '@/locales';
import { formatMoney } from '@/utils/format';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminFinanceAnnualRevenue' });

const loading = ref(false);
const loadError = ref('');
const rows = ref<AnnualRevenueMonthRow[]>([]);
const summary = ref<NonNullable<Awaited<ReturnType<typeof adminApi.annualRevenue.summary>>['summary']>>({});
const year = ref(new Date().getFullYear());
const chartRef = ref<HTMLElement | null>(null);

echarts.use([TooltipComponent, GridComponent, LineChart, CanvasRenderer]);

let chart: { setOption: (option: unknown) => void; resize: () => void; dispose: () => void } | null = null;

const yearOptions = computed(() => {
  const current = new Date().getFullYear();
  return Array.from({ length: 6 }, (_, index) => current - index);
});

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'month', title: t('finance.annualRevenue.month'), width: 140 },
  { colKey: 'amount', title: t('finance.annualRevenue.amount'), minWidth: 160 },
  { colKey: 'quantity', title: t('finance.annualRevenue.quantity'), width: 140 },
  { colKey: 'invoiceCount', title: t('finance.annualRevenue.invoiceCount'), width: 140 },
];

const summaryCards = computed(() => [
  {
    key: 'total',
    label: t('finance.annualRevenue.totalAmount'),
    value: formatMoney(summary.value?.total_amount),
    hint: '',
  },
  {
    key: 'invoices',
    label: t('finance.annualRevenue.totalInvoices'),
    value: String(summary.value?.total_invoices ?? 0),
    hint: '',
  },
  {
    key: 'quantity',
    label: t('finance.annualRevenue.totalQuantity'),
    value: String(summary.value?.total_quantity ?? 0),
    hint: '',
  },
]);

async function loadData() {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await adminApi.annualRevenue.summary({ year: year.value });
    rows.value = Array.isArray(response.list) ? response.list : [];
    summary.value = response.summary || {};
    await nextTick();
    renderChart();
  } catch (error) {
    console.error('[finance/annual-revenue] 年度收入加载失败:', error);
    rows.value = [];
    summary.value = {};
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
    MessagePlugin.error(errorMessage(error, t('finance.annualRevenue.loadFailed')));
  } finally {
    loading.value = false;
  }
}

async function renderChart() {
  if (!chartRef.value || !rows.value.length) return;
  if (!chart) {
    chart = echarts.init(chartRef.value) as unknown as typeof chart;
  }
  chart.setOption({
    grid: { left: 12, right: 16, top: 24, bottom: 8, containLabel: true },
    tooltip: { trigger: 'axis' },
    xAxis: {
      type: 'category',
      data: rows.value.map((row) => row.month),
      axisTick: { show: false },
    },
    yAxis: { type: 'value', splitLine: { lineStyle: { type: 'dashed' } } },
    series: [
      {
        name: t('finance.annualRevenue.amount'),
        type: 'line',
        smooth: true,
        areaStyle: { opacity: 0.12 },
        data: rows.value.map((row) => Number(row.amount ?? 0)),
      },
    ],
  });
  chart.resize();
}

function handleResize() {
  chart?.resize();
}

watch(year, () => loadData());

onMounted(() => {
  loadData();
  window.addEventListener('resize', handleResize);
});

onBeforeUnmount(() => {
  window.removeEventListener('resize', handleResize);
  chart?.dispose();
  chart = null;
});
</script>
