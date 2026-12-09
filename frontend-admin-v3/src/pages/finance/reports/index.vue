<template>
  <div class="finance-reports-page">
    <!-- 页内 tab：侧栏「财务 → 经营报表」只留一个入口，三张报表在此切换 -->
    <t-tabs :value="activeTab" class="report-tabs" @change="handleTabChange">
      <t-tab-panel v-for="item in REPORT_TABS" :key="item.value" :value="item.value" :label="item.label" />
    </t-tabs>

    <component :is="activeComponent" />
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { t } from '@/locales';

import AnnualRevenuePage from '../annual-revenue/index.vue';
import ProductIncomePage from '../product-income/index.vue';
import RevenueRankingPage from '../revenue-ranking/index.vue';

defineOptions({ name: 'AdminFinanceReports' });

type ReportTab = 'product-income' | 'annual-revenue' | 'revenue-ranking';

const REPORT_TABS: Array<{ value: ReportTab; label: string }> = [
  { value: 'product-income', label: t('finance.reports.productIncome') },
  { value: 'annual-revenue', label: t('finance.reports.annualRevenue') },
  { value: 'revenue-ranking', label: t('finance.reports.revenueRanking') },
];

/** 三个 tab 各对应一个真实路由，切 tab 时改 URL，书签与回退都还能用。 */
const TAB_PATHS: Record<ReportTab, string> = {
  'product-income': '/admin/finance/product-income',
  'annual-revenue': '/admin/finance/annual-revenue',
  'revenue-ranking': '/admin/finance/revenue-ranking',
};

const route = useRoute();
const router = useRouter();

const activeTab = ref<ReportTab>(resolveTab());

const activeComponent = computed(() => {
  switch (activeTab.value) {
    case 'annual-revenue':
      return AnnualRevenuePage;
    case 'revenue-ranking':
      return RevenueRankingPage;
    default:
      return ProductIncomePage;
  }
});

function resolveTab(): ReportTab {
  const metaTab = String(route.meta.reportTab ?? '');
  if (metaTab === 'annual-revenue' || metaTab === 'revenue-ranking') return metaTab;
  return 'product-income';
}

function handleTabChange(value: string | number) {
  const tab = String(value) as ReportTab;
  if (!TAB_PATHS[tab]) return;
  router.replace(TAB_PATHS[tab]);
}

watch(
  () => route.meta.reportTab,
  () => {
    activeTab.value = resolveTab();
  },
);
</script>
