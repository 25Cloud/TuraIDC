<template>
  <div class="finance-orders-page">
    <!-- 页内 tab 条：侧栏「财务 → 订单」只留一个入口（全部订单），4 种口径在页内切换。 -->
    <t-tabs :value="activeTab" class="order-tabs" @change="handleTabChange">
      <t-tab-panel v-for="item in ORDER_TAB_OPTIONS" :key="item.value" :value="item.value" :label="item.label" />
    </t-tabs>

    <t-card :bordered="false">
      <div class="order-filter">
        <t-input
          v-model="filters.keyword"
          class="filter-keyword"
          clearable
          :placeholder="$t('orders.index.searchPlaceholder')"
          @enter="handleSearch"
          @clear="handleSearch"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select
          v-if="mode === 'orders' || mode === 'all'"
          v-model="filters.type"
          class="filter-type"
          clearable
          :placeholder="$t('orders.index.typePlaceholder')"
          @change="handleSearch"
        >
          <t-option v-for="item in orderTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-select
          v-if="mode === 'upgrade'"
          v-model="filters.upgrade_kind"
          class="filter-type"
          clearable
          :placeholder="$t('orders.index.configTypePlaceholder')"
          @change="handleSearch"
        >
          <t-option :label="$t('orders.index.all')" value="all" />
          <t-option :label="$t('orders.index.trafficPackage')" value="traffic_package" />
        </t-select>
        <t-select
          v-model="filters.status"
          class="filter-status"
          clearable
          :placeholder="$t('orders.index.statusPlaceholder')"
          @change="handleSearch"
        >
          <t-option v-for="item in orderStatusOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-date-picker
          v-model="filters.start_date"
          class="filter-start"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('orders.index.startDate')"
          @change="handleSearch"
        />
        <t-date-picker
          v-model="filters.end_date"
          class="filter-end"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('orders.index.endDate')"
          @change="handleSearch"
        />
      </div>

      <div v-if="!isMobile" class="admin-list-toolbar">
        <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
      </div>

      <!-- 分页器在错误块外：失败时仍可翻页/改每页条数，重试不必先恢复视图 -->
      <data-state
        :error="!!loadError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="loadError"
        :retry-text="$t('common.retry')"
        @retry="retryLoad"
      >
        <div v-if="!isMobile && !isCardView" class="table-scroll">
          <t-table row-key="id" :data="orders" :columns="columns" :loading="loading" hover table-layout="fixed">
            <template #order_no="{ row }">
              <button type="button" class="user-link" :disabled="!isEntityId(row.id)" @click="goDetail(row)">
                <strong>{{ fieldValue(row.order_no) }}</strong>
              </button>
            </template>
            <template #user="{ row }">
              <div class="stack-cell">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!isEntityId(row.user_id)"
                  @click="goUserLink(row.user_id)"
                >
                  <strong>{{ userName(row) }}</strong>
                  <span>{{ fieldValue(row.user?.email) }}</span>
                </button>
              </div>
            </template>
            <template #product="{ row }">
              <div class="stack-cell">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!canGoService(row.service?.id, row.user_id || row.user?.id)"
                  @click="goServiceDetail(row)"
                >
                  <strong>{{ fieldValue(row.product_full_path || row.product_name) }}</strong>
                </button>
                <span>{{ serviceIdLabel(row.service) }}</span>
              </div>
            </template>
            <template #type="{ row }">{{ row.type_label || orderTypeLabel(row.type) }}</template>
            <template #upgrade="{ row }">
              <div class="stack-cell">
                <strong>{{ row.upgrade_kind_label || $t('orders.index.extraConfig') }}</strong>
                <span>{{ fieldValue(row.upgrade_target_label || row.upgrade_mode) }}</span>
              </div>
            </template>
            <template #amount="{ row }">{{ formatMoney(row.amount) }}</template>
            <template #quantity="{ row }">{{ row.quantity || 1 }}</template>
            <template #status="{ row }">
              <status-tag :status-map="ORDER_STATUS_MAP" :status="row.status" />
            </template>
            <template #invoice="{ row }">
              <div class="stack-cell">
                <button type="button" class="user-link" :disabled="!isEntityId(row.id)" @click="goDetail(row)">
                  <strong>{{ fieldValue(row.invoice?.invoice_no) }}</strong>
                </button>
                <span v-if="row.invoice?.paid_at">
                  {{ $t('orders.index.paid') }}{{ formatDateTime(row.invoice.paid_at) }}
                </span>
              </div>
            </template>
            <template #createdAt="{ row }">{{ formatDateTime(row.created_at) }}</template>
            <template #operation="{ row }">
              <t-button size="small" variant="text" theme="primary" @click="goDetail(row)">
                {{ $t('orders.index.detail') }}
              </t-button>
            </template>
          </t-table>
        </div>

        <div v-if="isMobile || isCardView" class="order-mobile-list">
          <t-loading :loading="loading" size="small">
            <div
              v-if="orders.length"
              class="order-mobile-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in orders"
                :key="row.id"
                :title="fieldValue(row.order_no || row.id)"
                :eyebrow="mobileEyebrow"
                :subtitle="row.type_label || orderTypeLabel(row.type)"
                :description="fieldValue(row.product_full_path || row.product_name)"
                :highlight-label="$t('orders.index.orderAmount')"
                :highlight-value="formatMoney(row.amount)"
                :status-map="ORDER_STATUS_MAP"
                :status="row.status"
                :rows="orderMobileRows(row)"
                :action-options="[{ content: $t('orders.index.detail'), value: 'detail' }]"
                @action="(value) => handleMobileAction(value, row)"
              />
            </div>
            <t-empty v-else :description="$t('orders.index.empty')" />
          </t-loading>
        </div>
      </data-state>

      <div v-if="total > 0" class="pagination-row">
        <t-pagination
          :current="pagination.page"
          :page-size="pagination.page_size"
          :total="total"
          :page-size-options="[20, 50, 100]"
          show-jumper
          @change="handlePaginationChange"
        />
      </div>
    </t-card>
  </div>
</template>
<script setup lang="ts">
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';

const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-orders', 'list');

import './index.less';

import { ORDER_STATUS_MAP, ORDER_TYPE_MAP, toSelectOptions } from '@shared/statusConfig';
import DataState from '@shared/user-v3/components/DataState.vue';
import { SearchIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { OrderRecord } from '@/api/admin';
import { adminApi } from '@/api/admin';
import MobileRecordCard from '@/components/mobile-record-card/index.vue';
import StatusTag from '@/components/status-tag/index.vue';
import { useListPage } from '@/hooks/useListPage';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { canGoService, goOrder, goService, goUser, isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

type FinanceOrderMode = 'all' | 'orders' | 'renewals' | 'upgrade';

const ORDER_TAB_OPTIONS = [
  { value: 'all', label: t('finance.orders.allOrders') },
  { value: 'orders', label: t('finance.orders.newOrders') },
  { value: 'renewals', label: t('finance.orders.renewalOrders') },
  { value: 'upgrade', label: t('orders.index.extraConfig') },
];

const route = useRoute();
const router = useRouter();
const isMobile = useMediaQuery('(max-width: 768px)');

function normalizeMode(value: unknown): FinanceOrderMode | null {
  return ORDER_TAB_OPTIONS.some((o) => o.value === value) ? (value as FinanceOrderMode) : null;
}

function resolveTabFromRoute(): FinanceOrderMode {
  const q = route.query.tab as string;
  return normalizeMode(q) || normalizeMode(route.meta.orderTab) || 'all';
}
const activeTab = ref<FinanceOrderMode>(resolveTabFromRoute());

function syncTabFromRoute() {
  activeTab.value = resolveTabFromRoute();
}

/**
 * 切口径：只写 `?tab=`，path 不动。
 *
 * 侧栏「订单」只指向 /admin/finance/orders，保持 path 不变这一项才一直是高亮态；
 * URL 依旧可分享、可回退，历史 path（/normal、/renewals、/upgrades）也仍然可达
 * （靠 meta.orderTab 解析）。列表重载由下面的 activeTab watcher 负责。
 */
function handleTabChange(value: unknown) {
  const nextTab = normalizeMode(value);
  if (!nextTab || nextTab === activeTab.value) return;

  void router.replace({ query: { ...route.query, tab: nextTab } });
}

onMounted(syncTabFromRoute);
watch(() => [route.path, route.query.tab, route.meta.orderTab], syncTabFromRoute);

const orderTypeOptions = Object.entries(ORDER_TYPE_MAP).map(([value, label]) => ({ value, label }));
const mode = computed<FinanceOrderMode>(() => activeTab.value);
const orderStatusOptions = computed(() => toSelectOptions(ORDER_STATUS_MAP, false));
const mobileEyebrow = computed(() => {
  const found = ORDER_TAB_OPTIONS.find((o) => o.value === mode.value);
  return found?.label || t('orders.index.orderManagement');
});

const {
  filters,
  list: orders,
  total,
  loading,
  error: loadError,
  clearError,
  pagination,
  loadList,
  handleSearch,
  resetFilters,
  handlePaginationChange,
} = useListPage<Record<string, any>, OrderRecord>({
  defaultFilters: {
    keyword: '',
    type: '',
    upgrade_kind: 'all',
    status: '',
    start_date: '',
    end_date: '',
  },
  defaultPageSize: 20,
  onError: (error) => MessagePlugin.error(errorMessage(error, t('orders.index.loadFailed'))),
  fetch: async () => {
    resetListError();
    const apiCall =
      mode.value === 'renewals'
        ? adminApi.financeMenu.renewalOrders
        : mode.value === 'upgrade'
          ? adminApi.financeMenu.upgradeOrders
          : adminApi.orders.list;
    const response = await apiCall(buildParams());
    return response;
  },
});

/**
 * hook 只在 catch 里写 error，成功与重试开始时都不清空；
 * 不主动清的话，错误块会一直盖住新数据，重试也像没反应。
 */
function resetListError() {
  clearError();
}

function retryLoad() {
  resetListError();
  loadList();
}

const columns = computed<PrimaryTableCol<TableRowData>[]>(() => {
  const base: PrimaryTableCol<TableRowData>[] = [
    { colKey: 'order_no', title: t('finance.orderDetail.orderNo'), minWidth: 170 },
    { colKey: 'user', title: t('common.user'), minWidth: 180 },
    { colKey: 'product', title: t('finance.orders.productService'), minWidth: 240 },
    { colKey: 'type', title: t('common.type'), width: 110 },
  ];
  if (mode.value === 'upgrade') {
    base.push({ colKey: 'upgrade', title: t('finance.orders.upgradeConfig'), minWidth: 140 });
  }
  base.push(
    { colKey: 'amount', title: t('finance.orderDetail.amount'), width: 120 },
    { colKey: 'quantity', title: t('finance.orderDetail.quantity'), width: 80 },
    { colKey: 'status', title: t('common.status'), width: 110 },
    { colKey: 'invoice', title: t('finance.orders.invoice'), minWidth: 170 },
    { colKey: 'createdAt', title: t('common.time'), width: 170 },
    { colKey: 'operation', title: t('common.action'), width: 80, fixed: 'right' },
  );
  return base;
});

function buildParams() {
  const params: Record<string, unknown> = {
    page: pagination.page,
    page_size: pagination.page_size,
  };
  if (filters.keyword) params.keyword = filters.keyword;
  if (filters.status !== '') params.status = filters.status;
  if ((mode.value === 'orders' || mode.value === 'all') && filters.type) params.type = filters.type;
  if (mode.value === 'upgrade') params.upgrade_kind = filters.upgrade_kind || 'all';
  if (filters.start_date) params.start_date = filters.start_date;
  if (filters.end_date) params.end_date = filters.end_date;
  return params;
}

function goDetail(row: OrderRecord) {
  goOrder(router, row.id);
}

function goUserLink(userId: unknown) {
  goUser(router, userId);
}

function goServiceDetail(row: OrderRecord) {
  const service = toRecord(row.service);
  goService(router, service.id, row.user_id || toRecord(row.user).id);
}

function handleMobileAction(value: unknown, row: OrderRecord) {
  if (value === 'detail') goDetail(row);
}

function orderMobileRows(row: OrderRecord) {
  return [
    { label: t('common.user'), value: userName(row) },
    { label: t('finance.orders.quantity'), value: String(row.quantity || 1) },
    { label: t('common.service'), value: serviceIdLabel(row.service) },
    { label: t('finance.orders.invoiceRef'), value: fieldValue(row.invoice?.invoice_no) },
    { label: t('common.time'), value: formatDateTime(row.created_at) },
  ];
}

// Tab 切换时重置筛选并重新加载
watch(activeTab, () => resetFilters());

function userName(row: OrderRecord) {
  const user = toRecord(row.user);
  return fieldValue(
    user.nickname ||
      user.display_name ||
      user.email ||
      (row.user_id ? t('orders.index.userFallback', { id: row.user_id }) : ''),
  );
}

function serviceIdLabel(service: unknown) {
  const record = toRecord(service);
  return fieldValue(record.service_id || record.id);
}

function orderTypeLabel(type: unknown) {
  return ORDER_TYPE_MAP[String(type || '')] || fieldValue(type);
}

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}
</script>
