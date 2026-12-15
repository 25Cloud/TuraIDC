<template>
  <div class="finance-tax-invoices-page">
    <t-card :bordered="false">
      <div class="tax-invoice-toolbar">
        <t-input
          v-model="filters.keyword"
          clearable
          :placeholder="$t('finance.taxInvoices.searchPlaceholder')"
          class="toolbar-keyword"
          @enter="handleSearch"
          @clear="handleSearch"
        />
        <t-select
          v-model="filters.status"
          clearable
          :placeholder="$t('finance.taxInvoices.allStatus')"
          @change="handleSearch"
        >
          <t-option v-for="item in STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-select
          v-model="filters.invoice_kind"
          clearable
          :placeholder="$t('finance.taxInvoices.allKind')"
          @change="handleSearch"
        >
          <t-option v-for="item in KIND_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
        <t-button theme="primary" variant="outline" @click="handleSearch">{{ $t('common.search') }}</t-button>
      </div>
    </t-card>

    <t-card :bordered="false">
      <data-state
        :error="!!loadError"
        :error-text="$t('common.listPage.loadFailed')"
        :error-detail="loadError"
        :retry-text="$t('common.retry')"
        @retry="loadData"
      >
        <t-table
          row-key="id"
          :data="records"
          :columns="columns"
          :loading="loading"
          :pagination="pagination"
          @page-change="handlePageChange"
        >
          <template #amount="{ row }">¥{{ row.amount }}</template>
          <template #status="{ row }">
            <t-tag :theme="statusTheme(row.status)" variant="light">{{ row.status_label }}</t-tag>
          </template>
          <template #op="{ row }">
            <t-space>
              <t-link theme="primary" hover="color" @click="openDetail(row)">
                {{ $t('common.detail') }}
              </t-link>
              <t-link v-if="row.status === 'pending'" theme="success" hover="color" @click="approve(row)">
                {{ $t('finance.taxInvoices.approve') }}
              </t-link>
            </t-space>
          </template>
        </t-table>
      </data-state>
    </t-card>

    <!-- 详情与操作抽屉 -->
    <t-drawer
      v-model:visible="detailVisible"
      :header="$t('finance.taxInvoices.detailTitle')"
      size="720px"
      :footer="false"
    >
      <template v-if="detail">
        <t-descriptions :column="2" bordered size="small">
          <t-descriptions-item :label="$t('finance.taxInvoices.colApplicationNo')">
            {{ detail.application_no }}
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.colStatus')">
            <t-tag :theme="statusTheme(detail.status)" variant="light">{{ detail.status_label }}</t-tag>
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.fieldKind')">
            {{ detail.invoice_kind_label }}
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.colAmount')"> ¥{{ detail.amount }} </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.fieldCompanyName')">
            {{ detail.company_name }}
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.fieldTaxNo')">
            {{ detail.tax_no || '—' }}
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.fieldCustomer')">
            {{ detail.user?.email || '—' }}
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.taxInvoices.colCreatedAt')">
            {{ detail.created_at || '—' }}
          </t-descriptions-item>
          <t-descriptions-item v-if="detail.reject_reason" :label="$t('finance.taxInvoices.colRejectReason')" :span="2">
            <span class="tax-invoice-reject">{{ detail.reject_reason }}</span>
          </t-descriptions-item>
        </t-descriptions>

        <h3 class="tax-invoice-block-title">{{ $t('finance.taxInvoices.blockInvoices') }}</h3>
        <t-table row-key="invoice_id" :data="detailInvoices" :columns="invoiceColumns" size="small">
          <template #amount="{ row }">¥{{ row.amount }}</template>
        </t-table>

        <template v-if="detailTaxInvoices.length">
          <h3 class="tax-invoice-block-title">{{ $t('finance.taxInvoices.blockIssued') }}</h3>
          <t-table row-key="id" :data="detailTaxInvoices" :columns="issuedColumns" size="small">
            <template #amount="{ row }">¥{{ row.amount }}</template>
            <template #op="{ row }">
              <t-link v-if="row.status === 'valid'" theme="danger" hover="color" @click="voidInvoice(row)">
                {{ $t('finance.taxInvoices.voidAction') }}
              </t-link>
              <span v-else class="tax-invoice-muted">{{ row.void_reason || '—' }}</span>
            </template>
          </t-table>
        </template>

        <!-- 操作区：按状态显示可用动作 -->
        <div class="tax-invoice-actions">
          <template v-if="detail.status === 'pending'">
            <t-button theme="success" @click="approve(detail)">{{ $t('finance.taxInvoices.approve') }}</t-button>
            <t-button theme="danger" variant="outline" @click="openRejectDialog(detail)">
              {{ $t('finance.taxInvoices.reject') }}
            </t-button>
          </template>

          <template v-if="detail.status === 'approved'">
            <t-button theme="primary" @click="openIssueDialog">{{ $t('finance.taxInvoices.issue') }}</t-button>
            <t-button theme="danger" variant="outline" @click="openRejectDialog(detail)">
              {{ $t('finance.taxInvoices.reject') }}
            </t-button>
          </template>

          <template v-if="detail.status === 'issued'">
            <t-button theme="primary" variant="outline" @click="openShipDialog">
              {{ $t('finance.taxInvoices.ship') }}
            </t-button>
          </template>
        </div>
      </template>
    </t-drawer>

    <!-- 开具发票 -->
    <t-dialog
      v-model:visible="issueDialogVisible"
      :header="$t('finance.taxInvoices.issueDialogTitle')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitIssue"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.taxInvoices.fieldTaxInvoiceNo')" required>
          <t-input
            v-model="issueForm.tax_invoice_no"
            :placeholder="$t('finance.taxInvoices.fieldTaxInvoiceNoPlaceholder')"
          />
        </t-form-item>
        <t-form-item :label="$t('finance.taxInvoices.fieldInvoiceCode')">
          <t-input v-model="issueForm.invoice_code" />
        </t-form-item>
        <t-form-item :label="$t('finance.taxInvoices.fieldFilePath')">
          <t-input v-model="issueForm.file_path" :placeholder="$t('finance.taxInvoices.fieldFilePathPlaceholder')" />
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 驳回 -->
    <t-dialog
      v-model:visible="rejectDialogVisible"
      :header="$t('finance.taxInvoices.rejectDialogTitle')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitReject"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.taxInvoices.colRejectReason')" required>
          <t-textarea
            v-model="rejectReason"
            :placeholder="$t('finance.taxInvoices.rejectReasonPlaceholder')"
            :autosize="{ minRows: 3 }"
          />
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 寄出 -->
    <t-dialog
      v-model:visible="shipDialogVisible"
      :header="$t('finance.taxInvoices.shipDialogTitle')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitShip"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.taxInvoices.fieldExpressCompany')" required>
          <t-input v-model="shipForm.express_company" />
        </t-form-item>
        <t-form-item :label="$t('finance.taxInvoices.fieldExpressNo')" required>
          <t-input v-model="shipForm.express_no" />
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 作废发票 -->
    <t-dialog
      v-model:visible="voidDialogVisible"
      :header="$t('finance.taxInvoices.voidAction')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitVoid"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.taxInvoices.colRejectReason')" required>
          <t-textarea
            v-model="voidReason"
            :placeholder="$t('finance.taxInvoices.voidReasonPrompt')"
            :autosize="{ minRows: 3 }"
          />
        </t-form-item>
      </t-form>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import DataState from '@shared/user-v3/components/DataState.vue';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import type {
  TaxInvoiceApplicationDetail,
  TaxInvoiceApplicationRecord,
  TaxInvoiceIssuedRecord,
  TaxInvoiceListParams,
} from '@/api/admin/taxInvoice';
import taxInvoiceApi from '@/api/admin/taxInvoice';

defineOptions({ name: 'AdminFinanceTaxInvoices' });

const { t } = useI18n();

const STATUS_OPTIONS = computed(() => [
  { value: 'pending', label: t('finance.taxInvoices.statusPending') },
  { value: 'approved', label: t('finance.taxInvoices.statusApproved') },
  { value: 'issued', label: t('finance.taxInvoices.statusIssued') },
  { value: 'shipped', label: t('finance.taxInvoices.statusShipped') },
  { value: 'rejected', label: t('finance.taxInvoices.statusRejected') },
  { value: 'cancelled', label: t('finance.taxInvoices.statusCancelled') },
]);

const KIND_OPTIONS = computed(() => [
  { value: 'normal', label: t('finance.taxInvoices.kindNormal') },
  { value: 'special', label: t('finance.taxInvoices.kindSpecial') },
  { value: 'electronic', label: t('finance.taxInvoices.kindElectronic') },
]);

const filters = reactive<TaxInvoiceListParams>({
  keyword: '',
  status: '',
  invoice_kind: '',
  page: 1,
  page_size: 20,
});

const loading = ref(false);
const loadError = ref('');
const records = ref<TaxInvoiceApplicationRecord[]>([]);
const total = ref(0);

const pagination = computed(() => ({
  current: filters.page ?? 1,
  pageSize: filters.page_size ?? 20,
  total: total.value,
  showJumper: true,
}));

const columns = computed(() => [
  { colKey: 'application_no', title: t('finance.taxInvoices.colApplicationNo'), width: 190 },
  { colKey: 'company_name', title: t('finance.taxInvoices.fieldCompanyName'), ellipsis: true },
  { colKey: 'invoice_kind_label', title: t('finance.taxInvoices.fieldKind'), width: 150 },
  { colKey: 'amount', title: t('finance.taxInvoices.colAmount'), width: 120, align: 'right' as const },
  { colKey: 'invoice_count', title: t('finance.taxInvoices.colInvoiceCount'), width: 90, align: 'right' as const },
  { colKey: 'status', title: t('finance.taxInvoices.colStatus'), width: 110 },
  { colKey: 'created_at', title: t('finance.taxInvoices.colCreatedAt'), width: 170 },
  { colKey: 'op', title: t('finance.taxInvoices.colOp'), width: 140, fixed: 'right' as const },
]);

const invoiceColumns = computed(() => [
  { colKey: 'invoice_no', title: t('finance.taxInvoices.colInvoiceNo'), width: 190 },
  { colKey: 'paid_at', title: t('finance.taxInvoices.colPaidAt'), width: 170 },
  { colKey: 'amount', title: t('finance.taxInvoices.colAmount'), width: 120, align: 'right' as const },
]);

const issuedColumns = computed(() => [
  { colKey: 'tax_invoice_no', title: t('finance.taxInvoices.fieldTaxInvoiceNo'), width: 180 },
  { colKey: 'amount', title: t('finance.taxInvoices.colAmount'), width: 110, align: 'right' as const },
  { colKey: 'status_label', title: t('finance.taxInvoices.colStatus'), width: 100 },
  { colKey: 'op', title: t('finance.taxInvoices.colOp'), width: 120 },
]);

// ── 详情 ──
const detailVisible = ref(false);
const detail = ref<TaxInvoiceApplicationDetail | null>(null);
const detailInvoices = ref<Array<{ invoice_id: number; invoice_no: string; amount: string; paid_at?: string | null }>>(
  [],
);
const detailTaxInvoices = ref<TaxInvoiceIssuedRecord[]>([]);

// ── 对话框 ──
const submitting = ref(false);
const issueDialogVisible = ref(false);
const rejectDialogVisible = ref(false);
const shipDialogVisible = ref(false);
const rejectReason = ref('');

const issueForm = reactive({ tax_invoice_no: '', invoice_code: '', file_path: '' });
const shipForm = reactive({ express_company: '', express_no: '' });

// 作废发票
const voidDialogVisible = ref(false);
const voidReason = ref('');
const voidTarget = ref<TaxInvoiceIssuedRecord | null>(null);

function statusTheme(status: string): 'success' | 'warning' | 'danger' | 'default' {
  switch (status) {
    case 'issued':
    case 'shipped':
      return 'success';
    case 'approved':
      return 'warning';
    case 'rejected':
      return 'danger';
    default:
      return 'default';
  }
}

async function loadData(): Promise<void> {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await taxInvoiceApi.applications(filters);
    records.value = response.list ?? [];
    total.value = response.total ?? 0;
  } catch (error) {
    loadError.value = error instanceof Error ? error.message : String(error);
    records.value = [];
    total.value = 0;
  } finally {
    loading.value = false;
  }
}

function handleSearch(): void {
  filters.page = 1;
  void loadData();
}

function handlePageChange(pageInfo: { current: number; pageSize: number }): void {
  filters.page = pageInfo.current;
  filters.page_size = pageInfo.pageSize;
  void loadData();
}

async function openDetail(row: TaxInvoiceApplicationRecord): Promise<void> {
  detailVisible.value = true;
  detail.value = null;
  detailInvoices.value = [];
  detailTaxInvoices.value = [];

  try {
    const response = await taxInvoiceApi.detail(row.id);
    detail.value = response.application;
    detailInvoices.value = response.invoices ?? [];
    detailTaxInvoices.value = response.tax_invoices ?? [];
  } catch {
    MessagePlugin.error(t('common.listPage.loadFailed'));
  }
}

async function refreshDetail(): Promise<void> {
  if (!detail.value) return;
  await openDetail(detail.value);
  await loadData();
}

async function approve(row: TaxInvoiceApplicationRecord): Promise<void> {
  try {
    await taxInvoiceApi.approve(row.id);
    MessagePlugin.success(t('finance.taxInvoices.approveSuccess'));
    await refreshDetail();
  } catch {
    // 拦截器已提示
  }
}

function openRejectDialog(_row: TaxInvoiceApplicationRecord): void {
  rejectReason.value = '';
  rejectDialogVisible.value = true;
}

async function submitReject(): Promise<void> {
  if (!detail.value) return;
  if (!rejectReason.value.trim()) {
    MessagePlugin.warning(t('finance.taxInvoices.rejectReasonPlaceholder'));
    return;
  }

  submitting.value = true;
  try {
    await taxInvoiceApi.reject(detail.value.id, rejectReason.value.trim());
    MessagePlugin.success(t('finance.taxInvoices.rejectSuccess'));
    rejectDialogVisible.value = false;
    await refreshDetail();
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

function openIssueDialog(): void {
  issueForm.tax_invoice_no = '';
  issueForm.invoice_code = '';
  issueForm.file_path = '';
  issueDialogVisible.value = true;
}

async function submitIssue(): Promise<void> {
  if (!detail.value) return;
  if (!issueForm.tax_invoice_no.trim()) {
    MessagePlugin.warning(t('finance.taxInvoices.fieldTaxInvoiceNoPlaceholder'));
    return;
  }

  submitting.value = true;
  try {
    await taxInvoiceApi.issue(detail.value.id, {
      tax_invoice_no: issueForm.tax_invoice_no.trim(),
      invoice_code: issueForm.invoice_code.trim(),
      file_path: issueForm.file_path.trim(),
    });
    MessagePlugin.success(t('finance.taxInvoices.issueSuccess'));
    issueDialogVisible.value = false;
    await refreshDetail();
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

function openShipDialog(): void {
  shipForm.express_company = '';
  shipForm.express_no = '';
  shipDialogVisible.value = true;
}

async function submitShip(): Promise<void> {
  if (!detail.value) return;
  if (!shipForm.express_company.trim() || !shipForm.express_no.trim()) {
    MessagePlugin.warning(t('finance.taxInvoices.fieldExpressNo'));
    return;
  }

  submitting.value = true;
  try {
    await taxInvoiceApi.ship(detail.value.id, {
      express_company: shipForm.express_company.trim(),
      express_no: shipForm.express_no.trim(),
    });
    MessagePlugin.success(t('finance.taxInvoices.shipSuccess'));
    shipDialogVisible.value = false;
    await refreshDetail();
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

/**
 * 作废发票：用页内对话框收集原因，不用 window.prompt
 * （原生弹窗在管理端体验差且被 lint 禁止）。
 */
function voidInvoice(row: TaxInvoiceIssuedRecord): void {
  voidTarget.value = row;
  voidReason.value = '';
  voidDialogVisible.value = true;
}

async function submitVoid(): Promise<void> {
  if (!voidTarget.value) return;
  if (!voidReason.value.trim()) {
    MessagePlugin.warning(t('finance.taxInvoices.voidReasonPrompt'));
    return;
  }

  submitting.value = true;
  try {
    await taxInvoiceApi.voidTaxInvoice(voidTarget.value.id, voidReason.value.trim());
    MessagePlugin.success(t('finance.taxInvoices.voidSuccess'));
    voidDialogVisible.value = false;
    await refreshDetail();
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

onMounted(() => {
  void loadData();
});
</script>
