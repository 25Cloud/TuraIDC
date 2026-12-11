<template>
  <div class="finance-reconciliation-page">
    <!-- D：手续费与净收入（独立区块，跟随自己的统计区间） -->
    <t-card :bordered="false" class="recon-fee-card">
      <div class="recon-fee-head">
        <h3>{{ $t('finance.paymentReconciliation.feeSection') }}</h3>
        <div class="recon-fee-filter">
          <t-date-picker
            v-model="feeFilters.start_date"
            class="filter-start"
            clearable
            mode="date"
            format="YYYY-MM-DD"
            value-type="YYYY-MM-DD"
            :placeholder="$t('finance.paymentReconciliation.startDate')"
          />
          <t-date-picker
            v-model="feeFilters.end_date"
            class="filter-end"
            clearable
            mode="date"
            format="YYYY-MM-DD"
            value-type="YYYY-MM-DD"
            :placeholder="$t('finance.paymentReconciliation.endDate')"
          />
          <t-button variant="outline" :loading="feeLoading" @click="loadFeeSummary">
            {{ $t('finance.paymentReconciliation.feeQuery') }}
          </t-button>
        </div>
      </div>

      <!-- 口径提示必须常驻且显眼：覆盖率不足 100% 时净收入只是下限 -->
      <t-alert class="recon-fee-alert" theme="warning" :message="$t('finance.paymentReconciliation.feeCoverageHint')" />

      <data-state
        :loading="feeLoading"
        :error="!!feeError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="feeError"
        :retry-text="$t('common.retry')"
        @retry="loadFeeSummary"
      >
        <section class="recon-fee-cards">
          <t-card v-for="item in feeCards" :key="item.key" :bordered="false">
            <span>{{ item.label }}</span>
            <strong :class="item.tone ? `is-${item.tone}` : ''">{{ item.value }}</strong>
          </t-card>
        </section>

        <div v-if="feeRows.length" class="table-scroll">
          <t-table row-key="gateway_key" :data="feeRows" :columns="feeColumns" hover table-layout="fixed">
            <template #gateway="{ row }">
              <div class="stack-cell">
                <strong>{{ fieldValue(row.gateway_label || row.gateway_key) }}</strong>
              </div>
            </template>
            <template #gross="{ row }">{{ formatMoney(row.gross_amount) }}</template>
            <template #fee="{ row }">{{ formatMoney(row.fee_amount) }}</template>
            <template #net="{ row }">{{ formatMoney(row.net_amount) }}</template>
            <template #coverage="{ row }">
              <span :class="coverageOf(row) < 100 ? 'is-danger' : 'is-ok'">{{ coverageLabel(coverageOf(row)) }}</span>
            </template>
          </t-table>
        </div>
        <t-empty v-else :description="$t('finance.paymentReconciliation.feeEmpty')" />
      </data-state>
    </t-card>

    <!-- A：对账批次列表 -->
    <t-card :bordered="false">
      <div class="recon-filter">
        <t-select
          v-model="filters.gateway_key"
          class="filter-gateway"
          clearable
          :placeholder="$t('finance.paymentReconciliation.filterGatewayAll')"
          @change="handleSearch"
        >
          <t-option v-for="item in gatewayOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-date-picker
          v-model="filters.start_date"
          class="filter-start"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.paymentReconciliation.startDate')"
          @change="handleSearch"
        />
        <t-date-picker
          v-model="filters.end_date"
          class="filter-end"
          clearable
          mode="date"
          format="YYYY-MM-DD"
          value-type="YYYY-MM-DD"
          :placeholder="$t('finance.paymentReconciliation.endDate')"
          @change="handleSearch"
        />
      </div>

      <div class="admin-list-toolbar recon-toolbar">
        <admin-view-mode-switch v-if="!isMobile" inline :mode="viewMode" @change="setViewMode" />
        <t-button theme="primary" @click="openImportDialog">
          <template #icon><upload-icon /></template>
          {{ $t('finance.paymentReconciliation.import') }}
        </t-button>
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
            <template #gateway="{ row }">{{ gatewayLabel(row.gateway_key) }}</template>
            <template #period="{ row }">{{ periodRange(row.period_start, row.period_end) }}</template>
            <template #mismatch="{ row }">
              <span :class="mismatchCount(row) > 0 ? 'is-danger' : ''">{{ mismatchCount(row) }}</span>
            </template>
            <template #diff="{ row }">
              <span :class="diffOf(row) > 0 ? 'amount-diff' : ''">{{ formatMoney(row.diff_total_amount) }}</span>
            </template>
            <template #matchRate="{ row }">{{ coverageLabel(matchRateOf(row)) }}</template>
            <template #createdAt="{ row }">{{ formatDateTime(row.created_at) }}</template>
            <template #operation="{ row }">
              <t-button size="small" variant="text" theme="primary" @click="openDetail(row)">
                {{ $t('finance.paymentReconciliation.viewAction') }}
              </t-button>
            </template>
          </t-table>
        </div>

        <div v-if="isMobile || isCardView" class="recon-mobile-list">
          <t-loading :loading="loading" size="small">
            <div
              v-if="records.length"
              class="recon-mobile-stack"
              :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
            >
              <mobile-record-card
                v-for="row in records"
                :key="row.id"
                :title="gatewayLabel(row.gateway_key)"
                :subtitle="periodRange(row.period_start, row.period_end)"
                :eyebrow="$t('finance.paymentReconciliation.batchSection')"
                :status-label="
                  mismatchCount(row) > 0
                    ? $t('finance.paymentReconciliation.hasDiff')
                    : $t('finance.paymentReconciliation.allMatched')
                "
                :status-theme="mismatchCount(row) > 0 ? 'warning' : 'success'"
                :highlight-label="$t('finance.paymentReconciliation.diffAmount')"
                :highlight-value="formatMoney(row.diff_total_amount)"
                :rows="reconMobileRows(row)"
                :action-options="[{ content: $t('finance.paymentReconciliation.viewAction'), value: 'detail' }]"
                @action="(value) => handleMobileAction(value, row)"
              />
            </div>
            <t-empty v-else :description="$t('finance.paymentReconciliation.empty')" />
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

    <!-- B：导入结算单对话框 -->
    <t-dialog
      v-model:visible="importState.visible"
      :header="$t('finance.paymentReconciliation.importTitle')"
      width="560px"
      :close-on-overlay-click="false"
      @close="closeImportDialog"
    >
      <t-form v-if="!importState.result" label-width="110px">
        <t-form-item :label="$t('finance.paymentReconciliation.gateway')">
          <t-select
            v-model="importForm.gateway_key"
            :placeholder="$t('finance.paymentReconciliation.filterGatewayAll')"
          >
            <t-option v-for="item in gatewayOptions" :key="item.value" :label="item.label" :value="item.value" />
          </t-select>
        </t-form-item>
        <t-form-item :label="$t('finance.paymentReconciliation.startDate')">
          <t-date-picker
            v-model="importForm.period_start"
            class="recon-import-date"
            mode="date"
            format="YYYY-MM-DD"
            value-type="YYYY-MM-DD"
            :placeholder="$t('finance.paymentReconciliation.startDate')"
          />
        </t-form-item>
        <t-form-item :label="$t('finance.paymentReconciliation.endDate')">
          <t-date-picker
            v-model="importForm.period_end"
            class="recon-import-date"
            mode="date"
            format="YYYY-MM-DD"
            value-type="YYYY-MM-DD"
            :placeholder="$t('finance.paymentReconciliation.endDate')"
          />
        </t-form-item>
        <t-form-item :label="$t('finance.paymentReconciliation.importFile')">
          <div class="recon-import-file">
            <t-button variant="outline" @click="chooseFile">
              <template #icon><upload-icon /></template>
              {{ $t('finance.paymentReconciliation.importChooseFile') }}
            </t-button>
            <span class="recon-import-file-name">{{
              importForm.file_name || $t('finance.paymentReconciliation.importNoFile')
            }}</span>
          </div>
          <p class="recon-import-hint">{{ $t('finance.paymentReconciliation.importFileHint') }}</p>
        </t-form-item>
        <t-form-item :label="$t('finance.paymentReconciliation.importDryRun')">
          <div class="recon-import-dryrun">
            <t-switch v-model="importForm.dry_run" />
            <p class="recon-import-hint">{{ $t('finance.paymentReconciliation.importDryRunHint') }}</p>
          </div>
        </t-form-item>
      </t-form>

      <div v-else class="recon-import-result">
        <t-alert
          :theme="importState.result.dry_run ? 'info' : 'success'"
          :message="
            importState.result.dry_run
              ? $t('finance.paymentReconciliation.importDryRunResult')
              : $t('finance.paymentReconciliation.importBatchCreated', { id: importState.result.batch_id ?? '-' })
          "
        />
        <div class="recon-detail-grid">
          <div v-for="cell in importResultCells" :key="cell.key">
            <span>{{ cell.label }}</span>
            <strong :class="cell.tone ? `is-${cell.tone}` : ''">{{ cell.value }}</strong>
          </div>
        </div>
      </div>

      <template #footer>
        <t-button variant="outline" @click="closeImportDialog">
          {{ importState.result ? $t('finance.paymentReconciliation.importClose') : $t('common.cancel') }}
        </t-button>
        <t-button v-if="!importState.result" theme="primary" :loading="importState.submitting" @click="submitImport">
          {{ $t('finance.paymentReconciliation.importSubmit') }}
        </t-button>
      </template>
    </t-dialog>

    <!-- C：批次详情抽屉 -->
    <t-drawer
      :visible="detailState.visible"
      :size="drawerSize"
      :header="$t('finance.paymentReconciliation.batchDetail')"
      :footer="false"
      @update:visible="(value: boolean) => (detailState.visible = value)"
      @close="closeDetail"
    >
      <data-state
        :loading="detailState.loading"
        :error="!!detailState.error"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="detailState.error"
        :retry-text="$t('common.retry')"
        @retry="loadDetail"
      >
        <section class="recon-detail-grid">
          <div v-for="cell in batchStatCells" :key="cell.key">
            <span>{{ cell.label }}</span>
            <strong :class="cell.tone ? `is-${cell.tone}` : ''">{{ cell.value }}</strong>
          </div>
        </section>

        <div class="recon-item-filter">
          <t-select
            v-model="detailFilters.mismatch_type"
            class="filter-type"
            clearable
            :placeholder="$t('finance.paymentReconciliation.filterTypeAll')"
            @change="loadDetail"
          >
            <t-option v-for="(label, value) in MISMATCH_TYPE_LABELS" :key="value" :label="label" :value="value" />
          </t-select>
          <t-select v-model="detailFilters.resolved" class="filter-resolved" @change="loadDetail">
            <t-option :label="$t('finance.paymentReconciliation.resolvedAll')" value="all" />
            <t-option :label="$t('finance.paymentReconciliation.resolvedUnresolved')" value="unresolved" />
            <t-option :label="$t('finance.paymentReconciliation.resolvedResolved')" value="resolved" />
          </t-select>
        </div>

        <div v-if="detailItems.length" class="table-scroll">
          <t-table row-key="id" :data="detailItems" :columns="itemColumns" hover table-layout="fixed">
            <template #type="{ row }">{{ fieldValue(row.mismatch_type_label || row.mismatch_type) }}</template>
            <template #channelAmount="{ row }">{{ formatMoney(row.channel_amount) }}</template>
            <template #localAmount="{ row }">{{ formatMoney(row.local_amount) }}</template>
            <template #diff="{ row }">
              <span :class="Number(row.diff_amount || 0) !== 0 ? 'amount-diff' : ''">{{
                formatMoney(row.diff_amount)
              }}</span>
            </template>
            <template #resolveState="{ row }">
              <t-tag v-if="row.resolved_at" theme="success" variant="light">
                {{ $t('finance.paymentReconciliation.resolvedResolved') }}
              </t-tag>
              <t-tag v-else theme="warning" variant="light">
                {{ $t('finance.paymentReconciliation.resolvedUnresolved') }}
              </t-tag>
            </template>
            <template #operation="{ row }">
              <t-button v-if="!row.resolved_at" size="small" variant="text" theme="primary" @click="openResolve(row)">
                {{ $t('finance.paymentReconciliation.markResolved') }}
              </t-button>
            </template>
          </t-table>
        </div>
        <t-empty v-else :description="$t('finance.paymentReconciliation.itemEmpty')" />
      </data-state>
    </t-drawer>

    <!-- 标记已处理：备注弹窗 -->
    <t-dialog
      v-model:visible="resolveState.visible"
      :header="$t('finance.paymentReconciliation.resolveTitle')"
      width="480px"
      :close-on-overlay-click="false"
      @close="closeResolve"
    >
      <t-form label-width="90px">
        <t-form-item :label="$t('finance.paymentReconciliation.resolveNote')">
          <t-textarea
            v-model="resolveState.note"
            :autosize="{ minRows: 3, maxRows: 5 }"
            :maxlength="500"
            :placeholder="$t('finance.paymentReconciliation.resolveNotePlaceholder')"
          />
        </t-form-item>
      </t-form>
      <template #footer>
        <t-button variant="outline" @click="closeResolve">{{ $t('common.cancel') }}</t-button>
        <t-button theme="primary" :loading="resolveState.submitting" @click="confirmResolve">
          {{ $t('finance.paymentReconciliation.resolveConfirm') }}
        </t-button>
      </template>
    </t-dialog>

    <!-- 结算单由 FileReader 读成文本，不直接上传文件 -->
    <input
      ref="fileInputRef"
      class="hidden-file-input"
      type="file"
      accept=".csv,text/csv,text/plain"
      @change="handleFileChange"
    />
  </div>
</template>
<script setup lang="ts">
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';

defineOptions({ name: 'AdminFinancePaymentReconciliation' });

const {
  mode: viewMode,
  isCard: isCardView,
  setMode: setViewMode,
} = useAdminViewMode('admin-payment-reconciliations', 'list');

import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { UploadIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

import type {
  PaymentFeeSummary,
  PaymentFeeSummaryRow,
  PaymentReconciliationBatch,
  PaymentReconciliationGatewayOption,
  PaymentReconciliationImportSummary,
  PaymentReconciliationItemRecord,
} from '@/api/admin/finance';
import { paymentReconciliationApi } from '@/api/admin/finance';
import MobileRecordCard from '@/components/mobile-record-card/index.vue';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { errorMessage } from '@/utils/userMessage';

/** 与后端 PaymentReconciliationItem::typeLabels() 的键一一对应，筛选下拉用 */
const MISMATCH_TYPES = ['amount_mismatch', 'channel_only', 'local_only', 'duplicate'] as const;

const isMobile = useMediaQuery('(max-width: 768px)');

const gatewayOptions = ref<PaymentReconciliationGatewayOption[]>([]);

/* ---------- A. 批次列表 ---------- */

const loading = ref(false);
const loadError = ref('');
const records = ref<PaymentReconciliationBatch[]>([]);
const total = ref(0);

const filters = reactive({
  gateway_key: '',
  start_date: '',
  end_date: '',
});

const pagination = reactive({
  page: 1,
  page_size: 20,
});

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'gateway', title: t('finance.paymentReconciliation.gateway'), width: 150 },
  { colKey: 'period', title: t('finance.paymentReconciliation.period'), width: 210 },
  { colKey: 'channel_rows', title: t('finance.paymentReconciliation.channelRows'), width: 100 },
  { colKey: 'local_rows', title: t('finance.paymentReconciliation.localRows'), width: 100 },
  { colKey: 'matched_rows', title: t('finance.paymentReconciliation.matched'), width: 90 },
  { colKey: 'mismatch', title: t('finance.paymentReconciliation.mismatchTotal'), width: 100 },
  { colKey: 'diff', title: t('finance.paymentReconciliation.diffAmount'), width: 130 },
  { colKey: 'matchRate', title: t('finance.paymentReconciliation.matchRate'), width: 100 },
  { colKey: 'createdAt', title: t('finance.paymentReconciliation.createdAt'), width: 170 },
  { colKey: 'operation', title: t('common.action'), width: 80, fixed: 'right' },
];

function buildListParams(): Record<string, unknown> {
  const params: Record<string, unknown> = {
    page: pagination.page,
    page_size: pagination.page_size,
  };
  if (filters.gateway_key) params.gateway_key = filters.gateway_key;
  if (filters.start_date) params.start_date = filters.start_date;
  if (filters.end_date) params.end_date = filters.end_date;
  return params;
}

async function loadList() {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await paymentReconciliationApi.list(buildListParams());
    records.value = response.list;
    total.value = response.total;
    pagination.page = response.page;
    pagination.page_size = response.page_size;
  } catch (error) {
    console.error('[finance/payment-reconciliation] 对账批次加载失败:', error);
    records.value = [];
    total.value = 0;
    loadError.value = errorMessage(error, t('finance.paymentReconciliation.loadFailed'));
  } finally {
    loading.value = false;
  }
}

function handleSearch() {
  pagination.page = 1;
  loadList();
}

function handlePaginationChange(data: { current: number; pageSize: number }) {
  pagination.page = data.current;
  pagination.page_size = data.pageSize;
  loadList();
}

function handleMobileAction(value: unknown, row: PaymentReconciliationBatch) {
  if (value === 'detail') openDetail(row);
}

/** 差异合计 = 金额不符 + 渠道单边 + 我方单边，与后端 mismatchCount() 同口径（账单重复行单列） */
function mismatchCount(row: PaymentReconciliationBatch): number {
  return Number(row.amount_mismatch_rows || 0) + Number(row.channel_only_rows || 0) + Number(row.local_only_rows || 0);
}

function diffOf(row: { diff_total_amount?: string | number | null }): number {
  return Number(row.diff_total_amount || 0);
}

/**
 * 列表接口的批次行不带 match_rate（后端 paginateBatches 直出模型字段），
 * 这里按后端 matchRate() 同公式计算：matched_rows / channel_rows。
 */
function matchRateOf(row: PaymentReconciliationBatch): number {
  const channelRows = Number(row.channel_rows || 0);
  if (channelRows <= 0) return 0;
  return Math.round((Number(row.matched_rows || 0) / channelRows) * 10000) / 100;
}

function gatewayLabel(gatewayKey: unknown): string {
  const key = String(gatewayKey ?? '');
  if (!key) return '-';
  const option = gatewayOptions.value.find((item) => item.value === key);
  return option ? option.label : key;
}

/** 对账区间只展示日期部分；列表行是 ISO 时间、详情行是 "Y-m-d H:i:s"，取前 10 位两种都兼容 */
function periodRange(start?: unknown, end?: unknown): string {
  const datePart = (value: unknown) => (value ? String(value).slice(0, 10) : '-');
  return `${datePart(start)} ~ ${datePart(end)}`;
}

function reconMobileRows(row: PaymentReconciliationBatch) {
  return [
    { label: t('finance.paymentReconciliation.channelRows'), value: Number(row.channel_rows || 0) },
    { label: t('finance.paymentReconciliation.localRows'), value: Number(row.local_rows || 0) },
    { label: t('finance.paymentReconciliation.mismatchTotal'), value: mismatchCount(row) },
    { label: t('finance.paymentReconciliation.matchRate'), value: coverageLabel(matchRateOf(row)) },
    { label: t('finance.paymentReconciliation.createdAt'), value: formatDateTime(row.created_at) },
  ];
}

/* ---------- B. 导入结算单 ---------- */

const importState = reactive({
  visible: false,
  submitting: false,
  result: null as PaymentReconciliationImportSummary | null,
});

const importForm = reactive({
  gateway_key: '',
  period_start: '',
  period_end: '',
  dry_run: false,
  file_name: '',
  content: '',
});

const fileInputRef = ref<HTMLInputElement | null>(null);

function openImportDialog() {
  importState.visible = true;
}

function closeImportDialog() {
  importState.visible = false;
  importState.result = null;
  importForm.gateway_key = '';
  importForm.period_start = '';
  importForm.period_end = '';
  importForm.dry_run = false;
  importForm.file_name = '';
  importForm.content = '';
}

function chooseFile() {
  fileInputRef.value?.click();
}

/** 后端 content 校验 max:5120 字符，超限在这里拦下，避免提交后才被 422 */
function handleFileChange(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  // 清空 value 让同一份文件可重复选择
  input.value = '';
  if (!file) return;

  const reader = new FileReader();
  reader.onload = () => {
    const content = String(reader.result ?? '');
    if (content.length > 5120) {
      importForm.content = '';
      importForm.file_name = '';
      MessagePlugin.warning(t('finance.paymentReconciliation.importFileTooLarge'));
      return;
    }
    importForm.content = content;
    importForm.file_name = file.name;
  };
  reader.onerror = () => {
    importForm.content = '';
    importForm.file_name = '';
    MessagePlugin.error(t('finance.paymentReconciliation.importFileReadFailed'));
  };
  reader.readAsText(file);
}

async function submitImport() {
  if (!importForm.gateway_key) {
    MessagePlugin.warning(t('finance.paymentReconciliation.importGatewayRequired'));
    return;
  }
  if (!importForm.period_start || !importForm.period_end) {
    MessagePlugin.warning(t('finance.paymentReconciliation.importDateRequired'));
    return;
  }
  if (!importForm.content.trim()) {
    MessagePlugin.warning(t('finance.paymentReconciliation.importContentRequired'));
    return;
  }

  importState.submitting = true;
  try {
    importState.result = await paymentReconciliationApi.import({
      gateway_key: importForm.gateway_key,
      period_start: importForm.period_start,
      period_end: importForm.period_end,
      content: importForm.content,
      dry_run: importForm.dry_run,
    });
    MessagePlugin.success(t('finance.paymentReconciliation.importSuccess'));
    // 成功后刷新批次列表；dry_run 不落库，列表不会有新批次，刷新也无害
    loadList();
  } catch (error) {
    console.error('[finance/payment-reconciliation] 导入结算单失败:', error);
    MessagePlugin.error(errorMessage(error, t('finance.paymentReconciliation.importFailed')));
  } finally {
    importState.submitting = false;
  }
}

const importResultCells = computed(() => {
  const result = importState.result;
  if (!result) return [];
  return [
    {
      key: 'channel_rows',
      label: t('finance.paymentReconciliation.summaryChannelRows'),
      value: String(result.channel_rows ?? 0),
    },
    {
      key: 'local_rows',
      label: t('finance.paymentReconciliation.summaryLocalRows'),
      value: String(result.local_rows ?? 0),
    },
    {
      key: 'matched',
      label: t('finance.paymentReconciliation.summaryMatched'),
      value: String(result.matched_rows ?? 0),
    },
    {
      key: 'amount_mismatch',
      label: t('finance.paymentReconciliation.summaryAmountMismatch'),
      value: String(result.amount_mismatch_rows ?? 0),
    },
    {
      key: 'channel_only',
      label: t('finance.paymentReconciliation.summaryChannelOnly'),
      value: String(result.channel_only_rows ?? 0),
    },
    {
      key: 'local_only',
      label: t('finance.paymentReconciliation.summaryLocalOnly'),
      value: String(result.local_only_rows ?? 0),
    },
    {
      key: 'duplicate',
      label: t('finance.paymentReconciliation.summaryDuplicate'),
      value: String(result.duplicate_rows ?? 0),
    },
    {
      key: 'skipped',
      label: t('finance.paymentReconciliation.summarySkipped'),
      value: String(result.skipped_rows ?? 0),
    },
    {
      key: 'channel_total',
      label: t('finance.paymentReconciliation.summaryChannelTotal'),
      value: formatMoney(result.channel_total_amount),
    },
    {
      key: 'local_total',
      label: t('finance.paymentReconciliation.summaryLocalTotal'),
      value: formatMoney(result.local_total_amount),
    },
    {
      key: 'diff',
      label: t('finance.paymentReconciliation.summaryDiff'),
      value: formatMoney(result.diff_total_amount),
      tone: Number(result.diff_total_amount || 0) > 0 ? 'danger' : '',
    },
  ];
});

/* ---------- C. 批次详情抽屉 ---------- */

const detailState = reactive({
  visible: false,
  loading: false,
  error: '',
  batch: {} as PaymentReconciliationBatch,
  items: [] as PaymentReconciliationItemRecord[],
});

const detailFilters = reactive({
  mismatch_type: '',
  resolved: 'all',
});

const MISMATCH_TYPE_LABELS = MISMATCH_TYPES.reduce<Record<string, string>>((map, value) => {
  map[value] = t(`finance.paymentReconciliation.mismatchTypes.${value}`);
  return map;
}, {});

const itemColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'type', title: t('finance.paymentReconciliation.type'), width: 170 },
  { colKey: 'payment_no', title: t('finance.paymentReconciliation.paymentNo'), minWidth: 170 },
  { colKey: 'trade_no', title: t('finance.paymentReconciliation.tradeNo'), minWidth: 190 },
  { colKey: 'channelAmount', title: t('finance.paymentReconciliation.channelAmount'), width: 120 },
  { colKey: 'localAmount', title: t('finance.paymentReconciliation.localAmount'), width: 120 },
  { colKey: 'diff', title: t('finance.paymentReconciliation.diffAmount'), width: 110 },
  { colKey: 'detail', title: t('finance.paymentReconciliation.detail'), minWidth: 200 },
  { colKey: 'resolveState', title: t('finance.paymentReconciliation.resolveState'), width: 100 },
  { colKey: 'operation', title: t('common.action'), width: 110, fixed: 'right' },
];

const detailItems = computed(() => detailState.items);

const drawerSize = computed(() => (isMobile.value ? '100%' : '1080px'));

const batchStatCells = computed(() => {
  const batch = detailState.batch;
  return [
    {
      key: 'gateway',
      label: t('finance.paymentReconciliation.gateway'),
      value: fieldValue(batch.gateway_label || gatewayLabel(batch.gateway_key)),
    },
    {
      key: 'period',
      label: t('finance.paymentReconciliation.period'),
      value: periodRange(batch.period_start, batch.period_end),
    },
    {
      key: 'channel_rows',
      label: t('finance.paymentReconciliation.channelRows'),
      value: String(batch.channel_rows ?? 0),
    },
    { key: 'local_rows', label: t('finance.paymentReconciliation.localRows'), value: String(batch.local_rows ?? 0) },
    { key: 'matched', label: t('finance.paymentReconciliation.matched'), value: String(batch.matched_rows ?? 0) },
    {
      key: 'mismatch',
      label: t('finance.paymentReconciliation.mismatchTotal'),
      value: String(mismatchCount(batch)),
      tone: mismatchCount(batch) > 0 ? 'danger' : '',
    },
    {
      key: 'channel_total',
      label: t('finance.paymentReconciliation.channelTotal'),
      value: formatMoney(batch.channel_total_amount),
    },
    {
      key: 'local_total',
      label: t('finance.paymentReconciliation.localTotal'),
      value: formatMoney(batch.local_total_amount),
    },
    {
      key: 'diff',
      label: t('finance.paymentReconciliation.diffAmount'),
      value: formatMoney(batch.diff_total_amount),
      tone: diffOf(batch) > 0 ? 'danger' : '',
    },
    {
      key: 'match_rate',
      label: t('finance.paymentReconciliation.matchRate'),
      value: coverageLabel(batch.match_rate ?? matchRateOf(batch)),
    },
    { key: 'file_name', label: t('finance.paymentReconciliation.fileName'), value: fieldValue(batch.file_name) },
    { key: 'operator', label: t('finance.paymentReconciliation.operator'), value: fieldValue(batch.operator) },
    { key: 'created_at', label: t('finance.paymentReconciliation.createdAt'), value: formatDateTime(batch.created_at) },
  ];
});

async function openDetail(row: PaymentReconciliationBatch) {
  detailState.visible = true;
  detailState.batch = { ...row };
  detailFilters.mismatch_type = '';
  detailFilters.resolved = 'all';
  await loadDetail();
}

async function loadDetail() {
  const id = detailState.batch.id;
  if (!id) return;
  detailState.loading = true;
  detailState.error = '';
  try {
    const params: { mismatch_type?: string; resolved?: string } = {};
    if (detailFilters.mismatch_type) params.mismatch_type = detailFilters.mismatch_type;
    if (detailFilters.resolved && detailFilters.resolved !== 'all') params.resolved = detailFilters.resolved;
    const response = await paymentReconciliationApi.detail(id, params);
    detailState.batch = response.batch;
    detailState.items = Array.isArray(response.items) ? response.items : [];
  } catch (error) {
    console.error('[finance/payment-reconciliation] 批次详情加载失败:', error);
    detailState.items = [];
    detailState.error = errorMessage(error, t('finance.paymentReconciliation.loadDetailFailed'));
  } finally {
    detailState.loading = false;
  }
}

function closeDetail() {
  detailState.visible = false;
  detailState.batch = {} as PaymentReconciliationBatch;
  detailState.items = [];
}

/* ---------- 标记已处理 ---------- */

const resolveState = reactive({
  visible: false,
  submitting: false,
  note: '',
  itemId: null as number | null,
});

function openResolve(item: PaymentReconciliationItemRecord) {
  resolveState.itemId = item.id;
  resolveState.note = '';
  resolveState.visible = true;
}

function closeResolve() {
  resolveState.visible = false;
  resolveState.itemId = null;
  resolveState.note = '';
}

async function confirmResolve() {
  const note = resolveState.note.trim();
  if (!resolveState.itemId) return;
  if (!note) {
    MessagePlugin.warning(t('finance.paymentReconciliation.resolveNoteRequired'));
    return;
  }

  resolveState.submitting = true;
  try {
    await paymentReconciliationApi.resolveItem(resolveState.itemId, note);
    MessagePlugin.success(t('finance.paymentReconciliation.resolveSuccess'));
    closeResolve();
    await loadDetail();
    loadList();
  } catch (error) {
    console.error('[finance/payment-reconciliation] 标记已处理失败:', error);
    MessagePlugin.error(errorMessage(error, t('finance.paymentReconciliation.resolveFailed')));
  } finally {
    resolveState.submitting = false;
  }
}

/* ---------- D. 手续费与净收入 ---------- */

const feeFilters = reactive({
  start_date: '',
  end_date: '',
});

const feeLoading = ref(false);
const feeError = ref('');
const feeSummary = ref<PaymentFeeSummary>({});

const feeColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'gateway', title: t('finance.paymentReconciliation.gateway'), minWidth: 160 },
  { colKey: 'payment_count', title: t('finance.paymentReconciliation.feeCount'), width: 120 },
  { colKey: 'gross', title: t('finance.paymentReconciliation.feeGross'), width: 140 },
  { colKey: 'fee', title: t('finance.paymentReconciliation.feeFee'), width: 140 },
  { colKey: 'net', title: t('finance.paymentReconciliation.feeNet'), width: 140 },
  { colKey: 'coverage', title: t('finance.paymentReconciliation.feeCoverage'), width: 140 },
];

function formatDateValue(date: Date): string {
  const pad = (value: number) => String(value).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

const feeRows = computed<PaymentFeeSummaryRow[]>(() => feeSummary.value.gateways || []);

const feeCards = computed(() => {
  const totals = feeSummary.value.totals || {};
  const coverage = Number(totals.fee_coverage || 0);
  return [
    {
      key: 'count',
      label: t('finance.paymentReconciliation.feeCount'),
      value: String(totals.payment_count ?? 0),
      tone: '',
    },
    {
      key: 'gross',
      label: t('finance.paymentReconciliation.feeGross'),
      value: formatMoney(totals.gross_amount),
      tone: '',
    },
    {
      key: 'fee',
      label: t('finance.paymentReconciliation.feeFee'),
      value: formatMoney(totals.fee_amount),
      tone: 'out',
    },
    { key: 'net', label: t('finance.paymentReconciliation.feeNet'), value: formatMoney(totals.net_amount), tone: 'in' },
    {
      key: 'coverage',
      label: t('finance.paymentReconciliation.feeCoverage'),
      value: coverageLabel(coverage),
      tone: coverage < 100 ? 'warn' : '',
    },
  ];
});

function coverageOf(row: { fee_coverage?: number }): number {
  return Number(row.fee_coverage || 0);
}

/** 百分比统一保留 2 位小数 */
function coverageLabel(value: unknown): string {
  return `${Number(value || 0).toFixed(2)}%`;
}

async function loadFeeSummary() {
  if (!feeFilters.start_date || !feeFilters.end_date) {
    MessagePlugin.warning(t('finance.paymentReconciliation.feeRangeRequired'));
    return;
  }
  feeLoading.value = true;
  feeError.value = '';
  try {
    feeSummary.value = await paymentReconciliationApi.feeSummary({
      start_date: feeFilters.start_date,
      end_date: feeFilters.end_date,
    });
  } catch (error) {
    console.error('[finance/payment-reconciliation] 手续费汇总加载失败:', error);
    feeSummary.value = {};
    feeError.value = errorMessage(error, t('common.listPage.loadFailed'));
  } finally {
    feeLoading.value = false;
  }
}

/* ---------- 初始化 ---------- */

async function loadOptions() {
  try {
    const response = await paymentReconciliationApi.options();
    gatewayOptions.value = Array.isArray(response.gateways) ? response.gateways : [];
  } catch (error) {
    // 渠道下拉加载失败不阻塞页面：筛选只是少一个可选项，导入对话框会提示无渠道可选
    console.error('[finance/payment-reconciliation] 渠道选项加载失败:', error);
    gatewayOptions.value = [];
  }
}

onMounted(() => {
  // 手续费统计默认看本月
  const now = new Date();
  feeFilters.start_date = formatDateValue(new Date(now.getFullYear(), now.getMonth(), 1));
  feeFilters.end_date = formatDateValue(now);

  loadOptions();
  loadList();
  loadFeeSummary();
});
</script>
