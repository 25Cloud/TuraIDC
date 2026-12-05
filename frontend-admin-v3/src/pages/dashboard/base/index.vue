<template>
  <t-loading :loading="loading" show-overlay>
    <data-state
      :error="!!loadError"
      :error-text="$t('common.listPage.loadFailed')"
      :error-detail="loadError"
      :retry-text="$t('common.retry')"
      @retry="loadDashboard"
    >
      <div class="dashboard-page">
        <top-panel :stats="dashboardStats" />

        <section class="chart-grid">
          <t-card
            :bordered="false"
            :title="$t('dashboard.base.productRevenueShare')"
            :subtitle="monthLabel || $t('dashboard.base.thisMonth')"
          >
            <div ref="productChartRef" class="chart-box" />
          </t-card>
          <t-card
            :bordered="false"
            :title="$t('dashboard.base.dailyRevenueTrend')"
            :subtitle="monthLabel || $t('dashboard.base.thisMonth')"
          >
            <div ref="dailyChartRef" class="chart-box" />
          </t-card>
        </section>

        <t-card
          :bordered="false"
          :title="$t('dashboard.base.recentInvoices')"
          :subtitle="$t('dashboard.base.recentInvoicesSubtitle')"
          class="recent-invoices-card"
        >
          <template #actions>
            <t-button theme="primary" variant="text" @click="goInvoiceList">{{
              $t('dashboard.base.viewAll')
            }}</t-button>
          </template>
          <t-table
            v-if="recentInvoices.length"
            row-key="id"
            :data="recentInvoices"
            :columns="invoiceColumns"
            :pagination="null"
            table-layout="fixed"
          >
            <template #invoice_no="{ row }">
              <button type="button" class="user-link invoice-no" @click="goInvoiceList">
                <strong>{{ row.invoice_no || `#${row.id}` }}</strong>
              </button>
            </template>
            <template #amount="{ row }">
              <strong>{{ formatCurrency(row.amount) }}</strong>
            </template>
            <template #status="{ row }">
              <status-tag :status-map="INVOICE_STATUS_MAP" :status="row.status" />
            </template>
            <template #created_at="{ row }">
              <span class="muted">{{ formatDateTime(row.created_at) }}</span>
            </template>
          </t-table>
          <t-empty
            v-else
            :title="$t('dashboard.base.emptyRecentInvoices')"
            :description="$t('dashboard.base.emptyRecentInvoicesDesc')"
          >
            <t-button theme="primary" variant="outline" @click="goInvoiceList">{{
              $t('dashboard.base.goToInvoiceList')
            }}</t-button>
          </t-empty>
        </t-card>
      </div>
    </data-state>
  </t-loading>
</template>
<script setup lang="ts">
import { INVOICE_STATUS_MAP } from '@shared/statusConfig';
import DataState from '@shared/user-v3/components/DataState.vue';
import { LineChart, PieChart } from 'echarts/charts';
import { GridComponent, LegendComponent, TooltipComponent } from 'echarts/components';
import * as echarts from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import {
  computed,
  nextTick,
  onActivated,
  onBeforeUnmount,
  onDeactivated,
  onMounted,
  ref,
  shallowRef,
  watch,
} from 'vue';
import { useRouter } from 'vue-router';

import type { DashboardStats, MonthlyRevenue, RecentInvoice } from '@/api/admin';
import { adminApi } from '@/api/admin';
import StatusTag from '@/components/status-tag/index.vue';
import { t } from '@/locales';
import { formatDateTime } from '@/utils/format';
import { errorMessage } from '@/utils/userMessage';

import TopPanel from './components/TopPanel.vue';

defineOptions({
  name: 'DashboardBase',
});

echarts.use([TooltipComponent, LegendComponent, GridComponent, LineChart, PieChart, CanvasRenderer]);

const router = useRouter();
const loading = ref(false);
/** 首页三个请求任一失败都算加载失败：失败时整页只剩空图空表，必须给重试入口 */
const loadError = ref('');
const recentInvoices = ref<RecentInvoice[]>([]);
const monthlyRevenue = shallowRef<MonthlyRevenue>({});
const dashboardStats = shallowRef<DashboardStats>({});
const productChartRef = ref<HTMLDivElement>();
const dailyChartRef = ref<HTMLDivElement>();
let resizeFrame = 0;
let productChart: echarts.ECharts | null = null;
let dailyChart: echarts.ECharts | null = null;

const invoiceColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'invoice_no', title: t('pages.dashboardBase.invoiceNo'), minWidth: 180 },
  { colKey: 'amount', title: t('pages.dashboardBase.amount'), width: 140, align: 'right' },
  { colKey: 'status', title: t('common.status'), width: 120 },
  { colKey: 'created_at', title: t('pages.dashboardBase.createdAt'), width: 180 },
];

const monthLabel = computed(() => monthlyRevenue.value.month_label || '');
const revenueByProduct = computed(() => monthlyRevenue.value.revenue_by_product || []);
const dailyRevenue = computed(() => monthlyRevenue.value.daily_revenue || []);
const productChartData = computed(() => {
  const grouped = new Map<string, number>();

  revenueByProduct.value.forEach((item) => {
    const name =
      String(item.label || item.product_name || item.name || t('dashboard.base.unknownProduct')).trim() ||
      t('dashboard.base.unknownProduct');
    const value = Number(item.income ?? item.amount ?? item.value ?? 0);

    grouped.set(name, (grouped.get(name) || 0) + value);
  });

  return Array.from(grouped, ([name, value]) => ({ name, value })).filter((item) => item.value > 0);
});

/** 账单号没有独立详情路由，统一点进账单列表（与卡片「查看全部」同一入口）。 */
function goInvoiceList() {
  router.push('/admin/finance/invoices');
}

function formatCurrency(value: unknown) {
  return `¥${Number(value || 0).toFixed(2)}`;
}

function ensureCharts() {
  if (productChartRef.value && !productChart) {
    productChart = echarts.init(productChartRef.value);
  }
  if (dailyChartRef.value && !dailyChart) {
    dailyChart = echarts.init(dailyChartRef.value);
  }
}

function renderCharts() {
  ensureCharts();

  productChart?.setOption({
    tooltip: { trigger: 'item' },
    legend: { bottom: 0, type: 'scroll' },
    series: [
      {
        type: 'pie',
        radius: ['45%', '70%'],
        center: ['50%', '42%'],
        // 商品名较长时外层标签会互相压住（看着挤成一团），
        // 名称与占比交给底部图例 + tooltip，图面保持干净。
        avoidLabelOverlap: true,
        label: { show: false },
        labelLine: { show: false },
        data: productChartData.value,
      },
    ],
  });

  dailyChart?.setOption({
    tooltip: { trigger: 'axis' },
    grid: { left: 36, right: 24, top: 24, bottom: 36 },
    xAxis: {
      type: 'category',
      data: dailyRevenue.value.map((item) => item.date || item.day || ''),
    },
    // 收入趋势只表达「进账」：单日退款会把点拉到 0 以下，ECharts 随即把
    // 轴下限画到 -100，看着像账目出错。负数按 0 记，退款明细在财务页看。
    yAxis: { type: 'value', min: 0 },
    series: [
      {
        type: 'line',
        smooth: true,
        areaStyle: {},
        data: dailyRevenue.value.map((item) => Math.max(0, Number(item.income ?? item.amount ?? 0))),
      },
    ],
  });
}

function resizeCharts() {
  productChart?.resize();
  dailyChart?.resize();
}

/**
 * 首屏 TBT 的大头是 echarts 初始化（zrender 树构建）的同步执行。
 * 这里把「实例创建 + 首次 setOption」推迟到图表容器可见、且浏览器空闲时再做，
 * 首屏关键渲染与可交互不被它抢占主线程。数据与组件仍是静态引入，只延后绘制时机。
 */
let chartScheduleToken = 0;

/** 等容器进入视口；始终不可见时超时放行，保证图表一定会画出来 */
function waitForChartsVisible(elements: Element[]) {
  if (typeof IntersectionObserver === 'undefined') return Promise.resolve();

  return new Promise<void>((resolve) => {
    const observer = new IntersectionObserver((entries) => {
      if (!entries.some((entry) => entry.isIntersecting)) return;
      observer.disconnect();
      resolve();
    });
    elements.forEach((element) => observer.observe(element));
    window.setTimeout(() => {
      observer.disconnect();
      resolve();
    }, 500);
  });
}

/** 等浏览器空闲；空闲回调被长期挤占时由 timeout 兜底 */
function waitForChartsIdle() {
  if (typeof window.requestIdleCallback !== 'function') return Promise.resolve();

  return new Promise<void>((resolve) => {
    window.requestIdleCallback(() => resolve(), { timeout: 1200 });
  });
}

/** 取消上一次尚未执行的调度，避免重复渲染与过期渲染 */
function cancelScheduledCharts() {
  chartScheduleToken += 1;
}

async function scheduleCharts() {
  const token = (chartScheduleToken += 1);
  const containers = [productChartRef.value, dailyChartRef.value].filter(Boolean) as HTMLDivElement[];
  if (!containers.length) return;

  await waitForChartsVisible(containers);
  if (token !== chartScheduleToken) return;

  await waitForChartsIdle();
  if (token !== chartScheduleToken) return;

  renderCharts();
}

function scheduleResizeCharts() {
  if (resizeFrame) return;
  resizeFrame = window.requestAnimationFrame(() => {
    resizeFrame = 0;
    resizeCharts();
  });
}

async function loadDashboard() {
  loading.value = true;
  loadError.value = '';
  try {
    const [recentInvoicesRes, monthlyRevenueRes, statsRes] = await Promise.all([
      adminApi.dashboardRecentInvoices(),
      adminApi.dashboardMonthlyRevenue(),
      adminApi.dashboardStats(),
    ]);
    recentInvoices.value = recentInvoicesRes?.recent_invoices || [];
    monthlyRevenue.value = monthlyRevenueRes || {};
    dashboardStats.value = statsRes || {};
  } catch (error) {
    console.error('[dashboard/base] 首页数据加载失败:', error);
    // 失败时清空数据，避免旧数据配着错误块让人误以为是最新的
    recentInvoices.value = [];
    monthlyRevenue.value = {};
    dashboardStats.value = {};
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
  } finally {
    loading.value = false;
    await nextTick();
    void scheduleCharts();
  }
}

watch(monthlyRevenue, () => {
  nextTick(() => {
    void scheduleCharts();
  });
});

onMounted(() => {
  loadDashboard();
  window.addEventListener('resize', scheduleResizeCharts);
});

onActivated(() => {
  // keep-alive 命中时(若后续放开保活)重新拉取并渲染
  loadDashboard();
});

onDeactivated(() => {
  // 切走时释放 echarts 实例，避免常驻内存；同时作废尚未执行的延迟渲染
  cancelScheduledCharts();
  productChart?.dispose();
  productChart = null;
  dailyChart?.dispose();
  dailyChart = null;
});

onBeforeUnmount(() => {
  cancelScheduledCharts();
  window.removeEventListener('resize', scheduleResizeCharts);
  if (resizeFrame) {
    window.cancelAnimationFrame(resizeFrame);
    resizeFrame = 0;
  }
  productChart?.dispose();
  productChart = null;
  dailyChart?.dispose();
  dailyChart = null;
});
</script>
<style lang="less" scoped>
.dashboard-page {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xl);
}

.chart-grid {
  display: grid;
  grid-template-columns: minmax(0, 0.9fr) minmax(0, 1.4fr);
  gap: var(--td-comp-margin-l);
}

.chart-box {
  width: 100%;
  height: 320px;
}

.recent-invoices-card :deep(.t-empty) {
  padding: var(--td-comp-paddingTB-xxl) 0;
}

.invoice-no {
  font-family: SFMono-Regular, Consolas, 'Liberation Mono', monospace;
}

.muted {
  color: var(--td-text-color-secondary);
}

@media (width <= 1200px) {
  .chart-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (width <= 640px) {
  .chart-box {
    height: 260px;
  }
}
</style>
