<template>
  <div class="finance-ledger-page">
    <!-- 页内 tab：侧栏只留「资金流水」一个入口，四种口径在此切换 -->
    <t-tabs :value="activeTab" class="ledger-tabs" @change="handleTabChange">
      <t-tab-panel v-for="item in LEDGER_TABS" :key="item.value" :value="item.value" :label="item.label" />
    </t-tabs>

    <!-- 汇总条跟着筛选条件走，所以单独放一张卡在最上方 -->
    <section class="ledger-summary">
      <t-card v-for="item in summaryCards" :key="item.key" :bordered="false" :loading="summaryLoading">
        <span>{{ item.label }}</span>
        <strong :class="item.tone ? `is-${item.tone}` : ''">{{ item.value }}</strong>
      </t-card>
    </section>

    <t-card :bordered="false">
      <div class="ledger-filter">
        <t-input
          v-model="filters.keyword"
          class="filter-keyword"
          clearable
          :placeholder="$t('finance.ledger.searchPlaceholder')"
          @enter="handleSearch"
          @clear="handleSearch"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select
          v-model="filters.direction"
          class="filter-direction"
          clearable
          :placeholder="$t('finance.ledger.filterDirection')"
          @change="handleSearch"
        >
          <t-option :label="$t('finance.ledger.directionIn')" value="in" />
          <t-option :label="$t('finance.ledger.directionOut')" value="out" />
        </t-select>
        <t-select
          v-model="filters.event_type"
          class="filter-event"
          clearable
          :placeholder="$t('finance.ledger.filterEventType')"
          @change="handleSearch"
        >
          <t-option v-for="item in eventTypeOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-date-picker
          v-model="filters.start_date"
          class="filter-start"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.ledger.startDate')"
          @change="handleSearch"
        />
        <t-date-picker
          v-model="filters.end_date"
          class="filter-end"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.ledger.endDate')"
          @change="handleSearch"
        />
      </div>

      <div v-if="!isMobile" class="admin-list-toolbar">
        <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
      </div>

      <data-state
        :error="!!loadError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="loadError"
        :retry-text="$t('common.retry')"
        @retry="loadList"
      >
        <div v-if="!isMobile && !isCardView" class="table-scroll">
          <t-table row-key="id" :data="records" :columns="columns" :loading="loading" hover table-layout="fixed">
            <template #occurredAt="{ row }">{{ formatDateTime(row.occurred_at || row.created_at) }}</template>
            <template #eventType="{ row }">
              <div class="stack-cell">
                <strong>{{ fieldValue(row.event_type_label) }}</strong>
                <span>{{ fieldValue(row.display?.subtitle || row.remark) }}</span>
              </div>
            </template>
            <template #user="{ row }">
              <div class="stack-cell">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!isEntityId(row.user?.id)"
                  @click="goUserDetail(row)"
                >
                  <strong>{{ userName(row.user) }}</strong>
                  <span>{{ fieldValue(row.user?.email) }}</span>
                </button>
              </div>
            </template>
            <template #scene="{ row }">{{ fieldValue(row.business_scene_label || row.display?.scene_label) }}</template>
            <template #amount="{ row }">
              <span :class="row.direction === 'out' ? 'amount-out' : 'amount-in'">{{ signedAmount(row) }}</span>
            </template>
            <template #balance="{ row }">{{ formatMoney(row.balance_after) }}</template>
            <template #operation="{ row }">
              <t-button size="small" variant="text" theme="primary" @click="openDetail(row)">{{
                $t('finance.ledger.detail')
              }}</t-button>
            </template>
          </t-table>
        </div>

        <div v-if="isMobile || isCardView" class="ledger-mobile-list">
          <t-loading :loading="loading" size="small">
            <div
              v-if="records.length"
              class="ledger-mobile-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in records"
                :key="row.id"
                :title="fieldValue(row.event_type_label)"
                :eyebrow="$t('finance.ledger.eyebrow')"
                :subtitle="fieldValue(row.business_scene_label || row.display?.scene_label)"
                :description="fieldValue(row.display?.subtitle || row.remark)"
                :highlight-label="$t('finance.ledger.amount')"
                :highlight-value="signedAmount(row)"
                :rows="ledgerMobileRows(row)"
                :action-options="[{ content: $t('finance.ledger.detailAction'), value: 'detail' }]"
                @action="(value) => handleMobileAction(value, row)"
              />
            </div>
            <t-empty v-else :description="$t('finance.ledger.empty')" />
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

    <t-drawer
      :visible="detailState.visible"
      :size="drawerSize"
      :header="$t('finance.ledger.detailTitle')"
      :footer="false"
      @update:visible="(value: boolean) => (detailState.visible = value)"
      @close="closeDetail"
    >
      <record-detail-page
        :loading="detailState.loading"
        :ready="Boolean(detailState.record.id)"
        :back-text="$t('finance.ledger.closeDetail')"
        :eyebrow="$t('finance.ledger.eyebrow')"
        :title="fieldValue(detailState.record.event_type_label || detailState.record.event_type)"
        :description="fieldValue(detailState.record.display?.subtitle || detailState.record.remark)"
        :status-label="fieldValue(detailState.record.display?.status_label)"
        :status-theme="detailStatusTheme"
        :metrics="detailMetrics"
        :tabs="detailTabs"
        :active-tab="detailTab"
        :empty-text="$t('finance.ledger.notFound')"
        @back="closeDetail"
        @refresh="reloadDetail"
        @update:active-tab="(value) => (detailTab = value)"
      >
        <template #relations>
          <t-button v-if="detailUserPath" variant="outline" size="small" @click="goUserDetail(detailState.record)">
            {{ $t('finance.ledger.viewUser') }}
          </t-button>
          <t-button v-if="detailInvoiceId" variant="outline" size="small" @click="goInvoice">
            {{ $t('finance.ledger.viewInvoice') }}
          </t-button>
          <t-button v-if="detailServiceId" variant="outline" size="small" @click="goServiceDetail(detailServiceId)">
            {{ $t('finance.ledger.viewService') }}
          </t-button>
        </template>

        <template #tab-basic>
          <section class="ledger-detail-section">
            <h4>{{ $t('finance.ledger.basicInfo') }}</h4>
            <div class="ledger-detail-grid">
              <div>
                <span>{{ $t('finance.ledger.ledgerId') }}</span>
                <strong>{{ fieldValue(detailState.record.ledger_id || detailState.record.id) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.eventType') }}</span>
                <strong>{{ fieldValue(detailState.record.event_type_label) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.direction') }}</span>
                <strong>{{ directionLabel(detailState.record.direction) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.amount') }}</span>
                <strong>{{ signedAmount(detailState.record) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.balanceAfter') }}</span>
                <strong>{{ formatMoney(detailState.record.balance_after) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.occurredAt') }}</span>
                <strong>{{ formatDateTime(detailState.record.occurred_at || detailState.record.created_at) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.operator') }}</span>
                <strong>{{ fieldValue(detailState.record.operator) }}</strong>
              </div>
              <div>
                <span>{{ $t('finance.ledger.traceId') }}</span>
                <strong>{{ fieldValue(detailState.record.trace_id) }}</strong>
              </div>
              <div class="is-wide">
                <span>{{ $t('finance.ledger.remark') }}</span>
                <strong>{{ fieldValue(detailState.record.remark) }}</strong>
              </div>
            </div>
          </section>
        </template>

        <template #tab-chain>
          <section class="ledger-detail-section">
            <h4>{{ $t('finance.ledger.sourceChain') }}</h4>
            <t-steps v-if="sourceChain.length" layout="vertical" theme="dot">
              <t-step-item v-for="node in sourceChain" :key="String(node.key)" :title="fieldValue(node.label)">
                <template #content>
                  <div class="ledger-chain-node">
                    <span>{{ fieldValue(node.no) }}</span>
                    <span v-if="node.status_label">{{ fieldValue(node.status_label) }}</span>
                    <span v-if="node.occurred_at">{{ formatDateTime(node.occurred_at) }}</span>
                    <p v-if="node.description">{{ fieldValue(node.description) }}</p>
                  </div>
                </template>
              </t-step-item>
            </t-steps>
            <t-empty v-else :description="$t('finance.ledger.noChain')" />

            <h4 class="is-spaced">{{ $t('finance.ledger.statusTimeline') }}</h4>
            <t-timeline v-if="statusTimeline.length">
              <t-timeline-item
                v-for="item in statusTimeline"
                :key="String(item.key)"
                :timestamp="fieldValue(item.occurred_at)"
              >
                <div class="ledger-timeline-item">
                  <strong>{{ fieldValue(item.label) }} · {{ fieldValue(item.status_label) }}</strong>
                  <span v-if="item.source">{{ fieldValue(item.source) }}</span>
                  <p v-if="item.description">{{ fieldValue(item.description) }}</p>
                </div>
              </t-timeline-item>
            </t-timeline>
            <t-empty v-else :description="$t('finance.ledger.noTimeline')" />
          </section>
        </template>

        <template #tab-audit>
          <section class="ledger-detail-section">
            <h4>{{ $t('finance.ledger.auditLogs') }}</h4>
            <div v-if="auditLogs.length" class="table-scroll">
              <t-table row-key="id" :data="auditLogs" :columns="auditColumns" table-layout="fixed" />
            </div>
            <t-empty v-else :description="$t('finance.ledger.noAuditLogs')" />

            <h4 class="is-spaced">{{ $t('finance.ledger.paymentCallbacks') }}</h4>
            <div v-if="paymentCallbacks.length" class="table-scroll">
              <t-table row-key="id" :data="paymentCallbacks" :columns="callbackColumns" table-layout="fixed" />
            </div>
            <t-empty v-else :description="$t('finance.ledger.noCallbacks')" />
          </section>
        </template>
      </record-detail-page>
    </t-drawer>
  </div>
</template>
<script setup lang="ts">
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';

defineOptions({ name: 'AdminFinanceLedger' });

const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-ledger', 'list');

import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { SearchIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';

import type { FinanceLedgerRecord, FinanceLedgerSummary } from '@/api/admin';
import { adminApi } from '@/api/admin';
import MobileRecordCard from '@/components/mobile-record-card/index.vue';
import RecordDetailPage from '@/components/record-detail-page/index.vue';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { goService, goUser, isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

type LedgerTab = 'all' | 'invoices' | 'balance' | 'recharge' | 'adjustment';
type Tone = 'in' | 'out' | '';

const LEDGER_TABS: Array<{ value: LedgerTab; label: string }> = [
  { value: 'all', label: t('finance.ledger.tabAll') },
  { value: 'invoices', label: t('finance.ledger.tabInvoices') },
  { value: 'balance', label: t('finance.ledger.tabBalance') },
  { value: 'recharge', label: t('finance.ledger.tabRecharge') },
  { value: 'adjustment', label: t('finance.ledger.tabAdjustment') },
];

/** 与后端 FinanceLedgerEventType::allowedFilterValues() 一一对应，改枚举时两边一起改。 */
const EVENT_TYPES = [
  'invoice_payment',
  'invoice_refund',
  'recharge',
  'manual_recharge',
  'manual_deduction',
  'referral_credit_cash',
  'system_adjustment',
  'verification_fee',
];

const router = useRouter();
const isMobile = useMediaQuery('(max-width: 768px)');
const activeTab = ref<LedgerTab>('all');
const loading = ref(false);
const summaryLoading = ref(false);
const loadError = ref('');
const records = ref<FinanceLedgerRecord[]>([]);
const total = ref(0);
const summary = ref<FinanceLedgerSummary>({});
const detailTab = ref('basic');

const filters = reactive({
  keyword: '',
  direction: '',
  event_type: '',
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
  record: {} as FinanceLedgerRecord,
});

const eventTypeOptions = computed(() => EVENT_TYPES.map((value) => ({ value, label: eventTypeLabel(value) })));

/** 事件类型中文标签；后端 FinanceLedgerResource 只给当前行的 label，筛选下拉需要全量。 */
function eventTypeLabel(value: string): string {
  const key = `finance.ledger.eventTypes.${value}`;
  return t(key);
}

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'occurredAt', title: t('finance.ledger.occurredAt'), width: 170 },
  { colKey: 'eventType', title: t('finance.ledger.eventType'), minWidth: 220 },
  { colKey: 'user', title: t('finance.ledger.user'), minWidth: 180 },
  { colKey: 'scene', title: t('finance.ledger.scene'), width: 130 },
  { colKey: 'amount', title: t('finance.ledger.amount'), width: 130 },
  { colKey: 'balance', title: t('finance.ledger.balanceAfter'), width: 130 },
  { colKey: 'operation', title: t('common.action'), width: 80, fixed: 'right' },
];

const auditColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'created_at', title: t('finance.ledger.auditAt'), width: 170 },
  { colKey: 'operator_name', title: t('finance.ledger.auditOperator'), width: 130 },
  { colKey: 'action', title: t('finance.ledger.auditAction'), width: 160 },
  { colKey: 'summary', title: t('finance.ledger.auditSummary'), minWidth: 320 },
];

const callbackColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'received_at', title: t('finance.ledger.callbackAt'), width: 170 },
  { colKey: 'callback_type', title: t('finance.ledger.callbackType'), width: 120 },
  { colKey: 'gateway_trade_no', title: t('finance.ledger.callbackTradeNo'), minWidth: 200 },
  { colKey: 'is_verified', title: t('finance.ledger.callbackVerified'), width: 120 },
];

const summaryCards = computed(() => [
  {
    key: 'total_in',
    label: t('finance.ledger.summaryTotalIn'),
    value: formatMoney(summary.value.total_in),
    tone: 'in' as Tone,
  },
  {
    key: 'total_out',
    label: t('finance.ledger.summaryTotalOut'),
    value: formatMoney(summary.value.total_out),
    tone: 'out' as Tone,
  },
  {
    key: 'recharge',
    label: t('finance.ledger.summaryRecharge'),
    value: formatMoney(summary.value.recharge_in),
    tone: '' as Tone,
  },
  {
    key: 'count',
    label: t('finance.ledger.summaryCount'),
    value: String(summary.value.total_count ?? 0),
    tone: '' as Tone,
  },
]);

const sourceChain = computed(() => asArray(detailState.record.audit?.source_chain));
const statusTimeline = computed(() => asArray(detailState.record.audit?.status_timeline));
const auditLogs = computed(() => asArray(detailState.record.audit?.audit_logs));
const paymentCallbacks = computed(() => asArray(detailState.record.audit?.payment_callbacks));

const drawerSize = computed(() => (isMobile.value ? '100%' : '880px'));

const detailStatusTheme = computed(() => {
  const badge = String(detailState.record.display?.badge_type || '').trim();
  if (badge === 'success' || badge === 'danger' || badge === 'warning') return badge;
  return 'default';
});

const detailMetrics = computed(() => [
  { label: t('finance.ledger.amount'), value: signedAmount(detailState.record), primary: true },
  { label: t('finance.ledger.balanceAfter'), value: formatMoney(detailState.record.balance_after) },
  { label: t('finance.ledger.occurredAt'), value: formatDateTime(detailState.record.occurred_at) },
]);

const detailTabs = computed(() => [
  { value: 'basic', label: t('finance.ledger.tabBasic') },
  { value: 'chain', label: t('finance.ledger.tabChain') },
  { value: 'audit', label: t('finance.ledger.tabAudit') },
]);

const detailUserPath = computed(() => isEntityId(detailState.record.user?.id));
const detailInvoiceId = computed(() => asId(detailState.record.invoice?.id));
const detailServiceId = computed(() => asId(detailState.record.related_service?.service_id));

function asArray(value: unknown): Array<Record<string, unknown>> {
  return Array.isArray(value) ? (value as Array<Record<string, unknown>>) : [];
}

function asId(value: unknown): number | string | null {
  if (value === null || value === undefined || value === '') return null;
  return isEntityId(value) ? (value as number | string) : null;
}

function buildParams(): Record<string, unknown> {
  const params: Record<string, unknown> = {
    page: pagination.page,
    page_size: pagination.page_size,
    tab: activeTab.value,
  };
  if (filters.keyword) params.keyword = filters.keyword;
  if (filters.direction) params.direction = filters.direction;
  if (filters.event_type) params.event_type = filters.event_type;
  if (filters.start_date) params.start_date = filters.start_date;
  if (filters.end_date) params.end_date = filters.end_date;
  return params;
}

function buildSummaryParams(): Record<string, unknown> {
  const params = buildParams();
  delete params.page;
  delete params.page_size;
  return params;
}

async function loadList() {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await adminApi.ledger.list(buildParams());
    records.value = response.list || [];
    total.value = Number(response.total || 0);
    pagination.page = Number(response.page || pagination.page);
    pagination.page_size = Number(response.page_size || pagination.page_size);
  } catch (error) {
    console.error('[finance/ledger] 资金流水加载失败:', error);
    records.value = [];
    total.value = 0;
    loadError.value = errorMessage(error, t('common.listPage.loadFailed'));
  } finally {
    loading.value = false;
  }
}

async function loadSummary() {
  summaryLoading.value = true;
  try {
    summary.value = await adminApi.ledger.summary(buildSummaryParams());
  } catch (error) {
    console.error('[finance/ledger] 汇总加载失败:', error);
    summary.value = {};
  } finally {
    summaryLoading.value = false;
  }
}

function reloadAll() {
  loadList();
  loadSummary();
}

function handleTabChange(value: string | number) {
  activeTab.value = String(value) as LedgerTab;
  pagination.page = 1;
  reloadAll();
}

function handleSearch() {
  pagination.page = 1;
  reloadAll();
}

function handlePaginationChange(data: { current: number; pageSize: number }) {
  pagination.page = data.current;
  pagination.page_size = data.pageSize;
  loadList();
}

async function openDetail(row: FinanceLedgerRecord) {
  detailState.visible = true;
  detailTab.value = 'basic';
  detailState.record = row;
  await reloadDetail();
}

async function reloadDetail() {
  const id = detailState.record.ledger_id || detailState.record.id;
  if (!id) return;
  detailState.loading = true;
  try {
    detailState.record = await adminApi.ledger.detail(id);
  } catch (error) {
    console.error('[finance/ledger] 详情加载失败:', error);
  } finally {
    detailState.loading = false;
  }
}

function closeDetail() {
  detailState.visible = false;
  detailState.record = {} as FinanceLedgerRecord;
}

function handleMobileAction(value: unknown, row: FinanceLedgerRecord) {
  if (value === 'detail') openDetail(row);
}

function ledgerMobileRows(row: FinanceLedgerRecord) {
  return [
    { label: t('finance.ledger.user'), value: userName(row.user) },
    { label: t('finance.ledger.balanceAfter'), value: formatMoney(row.balance_after) },
    { label: t('finance.ledger.occurredAt'), value: formatDateTime(row.occurred_at || row.created_at) },
  ];
}

function signedAmount(row: FinanceLedgerRecord): string {
  const amount = Math.abs(Number(row.change_amount ?? row.amount ?? 0));
  const sign = row.direction === 'out' ? '-' : '+';
  return `${sign}${formatMoney(amount)}`;
}

function directionLabel(direction: unknown): string {
  const value = String(direction ?? '');
  if (value === 'in') return t('finance.ledger.directionIn');
  if (value === 'out') return t('finance.ledger.directionOut');
  return fieldValue(value);
}

function userName(user: unknown) {
  const record = toRecord(user);
  return fieldValue(record.nickname || record.display_name || record.email);
}

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

function goUserDetail(row: FinanceLedgerRecord) {
  goUser(router, row.user?.id);
}

/**
 * 账单没有独立详情路由（详情是账单列表页里的抽屉），所以这里只回到账单列表，
 * 不假装能定位到具体某一张，避免用户点进去发现是空列表。
 */
function goInvoice() {
  router.push('/admin/finance/invoices');
}

function goServiceDetail(id: number | string) {
  const user = toRecord(detailState.record.user);
  goService(router, id, user.id);
}

onMounted(() => reloadAll());
</script>
