<template>
  <div class="finance-invoices-page">
    <t-card :bordered="false">
      <div class="invoice-filter">
        <t-input
          v-model="filters.keyword"
          class="filter-keyword"
          clearable
          :placeholder="$t('finance.invoices.searchPlaceholder')"
          @enter="handleSearch"
          @clear="handleSearch"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select
          v-model="filters.type"
          class="filter-type"
          clearable
          :placeholder="$t('finance.invoices.filterType')"
          @change="handleSearch"
        >
          <t-option v-for="item in invoiceTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-select
          v-model="filters.status"
          class="filter-status"
          clearable
          :placeholder="$t('finance.invoices.filterStatus')"
          @change="handleSearch"
        >
          <t-option v-for="item in invoiceStatusOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-date-picker
          v-model="filters.start_date"
          class="filter-start"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.invoices.startDate')"
          @change="handleSearch"
        />
        <t-date-picker
          v-model="filters.end_date"
          class="filter-end"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.invoices.endDate')"
          @change="handleSearch"
        />
      </div>

      <div v-if="!isMobile" class="admin-list-toolbar">
        <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
        <!-- 导出走浏览器直下：带当前筛选条件，CSV 已含 BOM，Excel 打开不乱码 -->
        <t-button theme="default" variant="outline" size="small" @click="exportCsv">
          {{ $t('common.export') }}
        </t-button>
      </div>

      <!-- 错误块只替换数据渲染区：筛选栏、工具栏、分页器与详情抽屉都留在外面 -->
      <data-state
        :error="!!loadError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="loadError"
        :retry-text="$t('common.retry')"
        @retry="loadList"
      >
        <div v-if="!isMobile && !isCardView" class="table-scroll">
          <t-table row-key="id" :data="invoices" :columns="columns" :loading="loading" hover table-layout="fixed">
            <template #invoice_no="{ row }">
              <button type="button" class="user-link" :disabled="!isEntityId(row.id)" @click="openDetail(row)">
                <strong>{{ fieldValue(row.invoice_no) }}</strong>
              </button>
            </template>
            <template #user="{ row }">
              <div class="stack-cell">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!isEntityId(row.user_id || row.user?.id)"
                  @click="goUserDetail(row)"
                >
                  <strong>{{ userName(row.user) }}</strong>
                  <span>{{ fieldValue(row.user?.email) }}</span>
                </button>
              </div>
            </template>
            <template #item="{ row }">
              <div class="stack-cell">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!canGoService(toRecord(row.service).id, row.user_id || row.user?.id)"
                  @click="goServiceDetail(row)"
                >
                  <strong>{{ invoiceTitle(row) }}</strong>
                </button>
                <span>{{ fieldValue(row.order?.order_no || row.summary?.highlight || row.order_no) }}</span>
              </div>
            </template>
            <template #type="{ row }">{{ row.type_label || invoiceTypeLabel(row.type) }}</template>
            <template #amount="{ row }">{{ formatMoney(row.amount) }}</template>
            <template #paid="{ row }">{{ formatMoney(row.paid_amount) }}</template>
            <template #status="{ row }">
              <status-tag :status-map="INVOICE_STATUS_MAP" :status="row.status" />
            </template>
            <template #createdAt="{ row }">{{ formatDateTime(row.created_at) }}</template>
            <template #paidAt="{ row }">{{ formatDateTime(row.paid_at) }}</template>
            <template #operation="{ row }">
              <t-space v-if="!isMobile" size="small">
                <t-button size="small" variant="text" theme="primary" @click="openDetail(row)">{{
                  $t('finance.invoices.detail')
                }}</t-button>
                <t-button
                  v-if="canCancel(row)"
                  size="small"
                  variant="text"
                  theme="danger"
                  :loading="cancelLoadingId === row.id"
                  @click="confirmCancel(row)"
                >
                  {{ $t('finance.invoices.cancel') }}
                </t-button>
              </t-space>
              <t-dropdown v-else :options="mobileActionOptions(row)" @click="handleMobileActionHandler(row)">
                <t-button size="small" variant="text">{{ $t('finance.invoices.more') }}</t-button>
              </t-dropdown>
            </template>
          </t-table>
        </div>

        <div v-if="isMobile || isCardView" class="invoice-mobile-list">
          <t-loading :loading="loading" size="small">
            <div
              v-if="invoices.length"
              class="invoice-mobile-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in invoices"
                :key="row.id"
                :title="fieldValue(row.invoice_no || row.id)"
                :eyebrow="$t('finance.invoices.eyebrow')"
                :subtitle="row.type_label || invoiceTypeLabel(row.type)"
                :description="invoiceTitle(row)"
                :highlight-label="$t('finance.invoices.amountLabel')"
                :highlight-value="formatMoney(row.amount)"
                :status-map="INVOICE_STATUS_MAP"
                :status="row.status"
                :rows="invoiceMobileRows(row)"
                :action-options="mobileActionOptions(row)"
                @action="(value) => handleMobileAction(value, row)"
              />
            </div>
            <t-empty v-else :description="$t('finance.invoices.empty')" />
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
          @change="handlePageChange"
        />
      </div>
    </t-card>

    <invoice-detail-drawer
      v-model:visible="detailState.visible"
      :loading="detailState.loading"
      :invoice="currentInvoice"
      :payments="invoicePayments"
      :items="invoiceItems"
      :logs="invoiceLogs"
      :status-label="invoiceStatusLabel(currentInvoice.status)"
      :status-theme="invoiceStatusTheme(currentInvoice.status)"
      :cancelable="canCancel(currentInvoice)"
      :cancel-loading="detailState.cancelLoading"
      @close="closeDetail"
      @refresh="reloadDetail"
      @cancel="confirmCancel(currentInvoice, true)"
      @view-order="(id) => goOrder(router, id)"
      @view-user="(id) => goUser(router, id)"
      @view-service="(id) => viewLinkedService(id, currentInvoice)"
    />
  </div>
</template>
<script setup lang="ts">
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';

defineOptions({ name: 'AdminFinanceInvoices' });

const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-invoices', 'list');

import './index.less';

import { INVOICE_STATUS_MAP, INVOICE_TYPE_MAP, toLabelMap, toTagTypeMap } from '@shared/statusConfig';
import DataState from '@shared/user-v3/components/DataState.vue';
import { SearchIcon } from 'tdesign-icons-vue-next';
import type { DropdownOption, PrimaryTableCol } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';

import type { InvoiceRecord } from '@/api/admin';
import { adminApi } from '@/api/admin';
import { getAdminToken } from '@/app/runtime/session';
import InvoiceDetailDrawer from '@/components/finance-record-detail/InvoiceDetailDrawer.vue';
import MobileRecordCard from '@/components/mobile-record-card/index.vue';
import StatusTag from '@/components/status-tag/index.vue';
import { AdminPermissions, hasPermissionInList } from '@/constants/permissions';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { canGoService, goOrder, goService, goUser, isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

const loading = ref(false);
/** 账单列表加载失败原因；为空才渲染表格/卡片 */
const loadError = ref('');
const invoices = ref<InvoiceRecord[]>([]);
const total = ref(0);
const cancelLoadingId = ref<number | string | null>(null);
const userStore = useUserStore();
const router = useRouter();
const isMobile = useMediaQuery('(max-width: 768px)');

const filters = reactive({
  keyword: '',
  type: '',
  status: '',
  start_date: '',
  end_date: '',
});

const pagination = reactive({
  page: 1,
  page_size: 20,
});

const detailState = reactive({
  visible: false,
  loading: false,
  cancelLoading: false,
  currentId: 0,
  detail: {
    invoice: {} as InvoiceRecord,
    payments: [] as Record<string, unknown>[],
    items: [] as Record<string, unknown>[],
    logs: [] as Record<string, unknown>[],
  },
});

const statusLabelMap = toLabelMap(INVOICE_STATUS_MAP);
const statusTypeMap = toTagTypeMap(INVOICE_STATUS_MAP);

const invoiceTypeOptions = Object.entries(INVOICE_TYPE_MAP)
  .filter(([value]) => value !== 'normal') // 历史兼容别名，不单独列出
  .map(([value, label]) => ({ value, label }));
const invoiceStatusOptions = Object.entries(statusLabelMap).map(([value, label]) => ({ value, label }));

const columns: PrimaryTableCol<InvoiceRecord>[] = [
  { colKey: 'invoice_no', title: t('finance.invoices.invoiceNo'), minWidth: 170 },
  { colKey: 'user', title: t('finance.invoices.user'), minWidth: 180 },
  { colKey: 'item', title: t('finance.invoices.item'), minWidth: 240 },
  { colKey: 'type', title: t('finance.invoices.type'), width: 120 },
  { colKey: 'amount', title: t('finance.invoices.amount'), width: 120 },
  { colKey: 'paid', title: t('finance.invoices.paid'), width: 120 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'createdAt', title: t('finance.invoices.createdAt'), width: 170 },
  { colKey: 'paidAt', title: t('finance.invoices.paidAt'), width: 170 },
  { colKey: 'operation', title: t('common.action'), width: 130, fixed: 'right' },
];

const currentInvoice = computed(() => detailState.detail.invoice || ({} as InvoiceRecord));
const invoicePayments = computed(() => detailState.detail.payments || []);
const invoiceItems = computed(() => {
  const sceneItems = currentInvoice.value.scene?.items;
  if (Array.isArray(sceneItems)) return sceneItems as Record<string, unknown>[];
  return detailState.detail.items || [];
});
const invoiceLogs = computed(() => detailState.detail.logs || []);

function userPermissions() {
  const info = userStore.userInfo as { permissions?: string[] };
  return Array.isArray(info.permissions) ? info.permissions : [];
}

function hasPermission(permission: string) {
  const permissions = userPermissions();
  return hasPermissionInList(permissions, permission);
}

function buildParams() {
  const params: Record<string, unknown> = {
    page: pagination.page,
    page_size: pagination.page_size,
  };
  if (filters.keyword) params.keyword = filters.keyword;
  if (filters.type) params.type = filters.type;
  if (filters.status !== '') params.status = filters.status;
  if (filters.start_date) params.start_date = filters.start_date;
  if (filters.end_date) params.end_date = filters.end_date;
  return params;
}

async function loadList() {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await adminApi.invoices.list(buildParams());
    invoices.value = response.list || [];
    total.value = Number(response.total || 0);
    pagination.page = Number(response.page || pagination.page);
    pagination.page_size = Number(response.page_size || pagination.page_size);
  } catch (error) {
    console.error('[finance/invoices] 账单列表加载失败:', error);
    // 列表清空并记录原因：否则失败后页面只剩「暂无数据」，看不出是请求挂了
    invoices.value = [];
    total.value = 0;
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
    MessagePlugin.error(errorMessage(error, t('finance.invoices.loadFailed')));
  } finally {
    loading.value = false;
  }
}

function handleSearch() {
  pagination.page = 1;
  loadList();
}

function handlePageChange(data: { current: number; pageSize: number }) {
  pagination.page = data.current;
  pagination.page_size = data.pageSize;
  loadList();
}

async function openDetail(row: InvoiceRecord) {
  if (!row.id) return;
  detailState.visible = true;
  detailState.currentId = Number(row.id);
  detailState.detail = { invoice: row, payments: [], items: [], logs: [] };
  await reloadDetail();
}

async function reloadDetail() {
  if (!detailState.currentId) return;
  detailState.loading = true;
  try {
    const response = await adminApi.invoices.detail(detailState.currentId);
    detailState.detail = normalizeInvoiceDetail(response, currentInvoice.value);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('finance.invoices.loadDetailFailed')));
  } finally {
    detailState.loading = false;
  }
}

function normalizeInvoiceDetail(payload: Record<string, unknown> = {}, fallback: InvoiceRecord = {}) {
  const invoice =
    payload.invoice && typeof payload.invoice === 'object'
      ? (payload.invoice as InvoiceRecord)
      : (payload as InvoiceRecord);
  return {
    invoice: {
      ...fallback,
      ...invoice,
      payment_summary: { ...(fallback.payment_summary || {}), ...(invoice.payment_summary || {}) },
      order: invoice.order || fallback.order || null,
      product: invoice.product || fallback.product || null,
      scene: invoice.scene || fallback.scene || {},
    },
    payments: Array.isArray(payload.payments) ? (payload.payments as Record<string, unknown>[]) : [],
    items: Array.isArray(payload.items) ? (payload.items as Record<string, unknown>[]) : [],
    logs: Array.isArray(payload.logs) ? (payload.logs as Record<string, unknown>[]) : [],
  };
}

function closeDetail() {
  detailState.visible = false;
  detailState.currentId = 0;
  detailState.cancelLoading = false;
  detailState.detail = { invoice: {}, payments: [], items: [], logs: [] };
}

function canCancel(row: InvoiceRecord) {
  const status = Number(row.status ?? -1);
  return hasPermission(AdminPermissions.INVOICE_MANAGE) && [0, 3].includes(status);
}

function confirmCancel(row: InvoiceRecord, fromDrawer = false) {
  const dialog = DialogPlugin.confirm({
    header: t('finance.invoices.cancelTitle'),
    body: t('finance.invoices.cancelConfirm', { invoiceNo: row.invoice_no || row.id }),
    theme: 'warning',
    confirmBtn: t('finance.invoices.confirmCancel'),
    cancelBtn: t('common.cancel'),
    async onConfirm() {
      await cancelInvoice(row, fromDrawer);
      dialog.hide();
    },
  });
}

async function cancelInvoice(row: InvoiceRecord, fromDrawer = false) {
  if (!row.id) return;
  if (fromDrawer) detailState.cancelLoading = true;
  cancelLoadingId.value = row.id;
  try {
    await adminApi.invoices.cancel(row.id);
    MessagePlugin.success(t('finance.invoices.canceled'));
    await loadList();
    if (detailState.currentId === Number(row.id)) await reloadDetail();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('finance.invoices.cancelFailed')));
  } finally {
    cancelLoadingId.value = null;
    detailState.cancelLoading = false;
  }
}

function mobileActionOptions(row: InvoiceRecord) {
  return [
    { content: t('finance.invoices.detailAction'), value: 'detail' },
    { content: t('finance.invoices.cancelAction'), value: 'cancel', disabled: !canCancel(row) },
  ];
}

function handleMobileActionHandler(row: InvoiceRecord) {
  return (data: DropdownOption) => handleMobileAction(data.value, row);
}

function handleMobileAction(action: unknown, row: InvoiceRecord) {
  if (action === 'detail') openDetail(row);
  if (action === 'cancel' && canCancel(row)) confirmCancel(row);
}

function invoiceMobileRows(row: InvoiceRecord) {
  return [
    { label: t('finance.invoices.user'), value: userName(row.user) },
    { label: t('finance.invoices.paid'), value: formatMoney(row.paid_amount) },
    { label: t('finance.invoices.order'), value: fieldValue(row.order?.order_no || row.order_no) },
    { label: t('common.create'), value: formatDateTime(row.created_at) },
    { label: t('finance.invoices.pay'), value: formatDateTime(row.paid_at), show: Boolean(row.paid_at) },
  ];
}

function invoiceTitle(row: InvoiceRecord) {
  return fieldValue(
    row.product_full_path ||
      row.combined_display_name ||
      row.product_display_name ||
      row.product_spec_display ||
      row.type_label ||
      invoiceTypeLabel(row.type),
  );
}

function goUserDetail(row: InvoiceRecord) {
  goUser(router, row.user_id || toRecord(row.user).id);
}

function goServiceDetail(row: InvoiceRecord) {
  const service = toRecord(row.service);
  goService(router, service.id, row.user_id || toRecord(row.user).id);
}

function viewLinkedService(id: unknown, row: InvoiceRecord) {
  goService(router, id, row.user_id || toRecord(row.user).id);
}

function invoiceTypeLabel(type: unknown) {
  return INVOICE_TYPE_MAP[String(type || '')] || fieldValue(type);
}

function invoiceStatusLabel(status: unknown) {
  return statusLabelMap[String(status ?? '')] || fieldValue(status);
}

function invoiceStatusTheme(status: unknown) {
  const value = statusTypeMap[String(status ?? '')] || 'default';
  return value === 'info' ? 'default' : value;
}

function userName(user: unknown) {
  const record = toRecord(user);
  return fieldValue(record.nickname || record.display_name || record.email);
}

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

/**
 * 导出当前筛选条件下的账单为 CSV。
 *
 * 用 fetch 拿 blob 再触发下载，而不是 window.open：
 * 管理端认证走 sanctum 的 Bearer token（路由是 auth:sanctum），
 * 不存在 cookie/session 兜底，window.open 发出的请求不带 Authorization
 * 头，必然 401。之前注释写的「token 由后端从 cookie/session 识别」是错的。
 *
 * 流式担忧可以接受：导出本身有 5 万行上限，且后端用 cursor 分块输出，
 * 浏览器拿到的是完整响应体，不是无界流。
 */
async function exportCsv() {
  const params = new URLSearchParams();

  Object.entries(filters).forEach(([key, value]) => {
    if (value !== '' && value !== null && value !== undefined) {
      params.append(key, String(value));
    }
  });

  const base = String(import.meta.env.VITE_API_BASE_URL || '/api');
  const token = getAdminToken();

  try {
    const response = await fetch(`${base}/v2/admin/exports/invoices?${params.toString()}`, {
      headers: token ? { Authorization: `Bearer ${token}` } : {},
    });

    if (!response.ok) {
      MessagePlugin.error(t('common.listPage.loadFailed'));
      return;
    }

    const blob = await response.blob();
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `invoices-${new Date().toISOString().slice(0, 10)}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  } catch {
    MessagePlugin.error(t('common.listPage.loadFailed'));
  }
}

onMounted(() => loadList());
</script>
