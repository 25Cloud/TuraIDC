<template>
  <section class="record-page client-tax-invoices">
    <t-tabs :value="activeTab" class="tax-invoice-tabs" @change="handleTabChange">
      <t-tab-panel value="apply" :label="$t('client.taxInvoices.tabApply')" />
      <t-tab-panel value="applications" :label="$t('client.taxInvoices.tabApplications')" />
      <t-tab-panel value="titles" :label="$t('client.taxInvoices.tabTitles')" />
    </t-tabs>

    <!-- ── 申请开票 ── -->
    <template v-if="activeTab === 'apply'">
      <t-card class="record-card" :bordered="false" :loading="availableLoading">
        <div class="tax-invoice-section__head">
          <h2 class="tax-invoice-section__title">{{ $t('client.taxInvoices.availableTitle') }}</h2>
          <p class="tax-invoice-section__desc">
            {{ $t('client.taxInvoices.availableDesc', { amount: available.total_amount || '0.00' }) }}
          </p>
        </div>

        <t-alert v-if="!availableInvoices.length" theme="info" :message="$t('client.taxInvoices.noAvailable')" />

        <template v-else>
          <t-table
            row-key="id"
            :data="availableInvoices"
            :columns="availableColumns"
            :selected-row-keys="selectedInvoiceIds"
            select-on-row-click
            @select-change="handleSelectChange"
          >
            <template #amount="{ row }">¥{{ row.amount }}</template>
          </t-table>

          <div class="tax-invoice-apply-bar">
            <span class="tax-invoice-apply-bar__selected">
              {{ $t('client.taxInvoices.selectedCount', { count: selectedInvoiceIds.length }) }}
            </span>
            <t-button theme="primary" :disabled="!selectedInvoiceIds.length" @click="openApplyDialog">
              {{ $t('client.taxInvoices.applyAction') }}
            </t-button>
          </div>
        </template>
      </t-card>

      <!-- 申请对话框 -->
      <t-dialog
        v-model:visible="applyDialogVisible"
        :header="$t('client.taxInvoices.applyDialogTitle')"
        :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
        @confirm="submitApplication"
      >
        <t-form label-align="top">
          <t-form-item :label="$t('client.taxInvoices.fieldTitle')" required>
            <t-select
              v-model="applyForm.invoice_title_id"
              :placeholder="$t('client.taxInvoices.fieldTitlePlaceholder')"
            >
              <t-option v-for="title in titles" :key="title.id" :label="titleLabel(title)" :value="title.id" />
            </t-select>
            <p v-if="!titles.length" class="tax-invoice-form__hint">
              {{ $t('client.taxInvoices.needTitleFirst') }}
            </p>
          </t-form-item>

          <t-form-item :label="$t('client.taxInvoices.fieldKind')" required>
            <t-radio-group v-model="applyForm.invoice_kind">
              <t-radio value="normal">{{ $t('client.taxInvoices.kindNormal') }}</t-radio>
              <t-radio value="special">{{ $t('client.taxInvoices.kindSpecial') }}</t-radio>
              <t-radio value="electronic">{{ $t('client.taxInvoices.kindElectronic') }}</t-radio>
            </t-radio-group>
          </t-form-item>

          <t-form-item :label="$t('client.taxInvoices.fieldRemark')">
            <t-input v-model="applyForm.remark" :placeholder="$t('client.taxInvoices.fieldRemarkPlaceholder')" />
          </t-form-item>
        </t-form>
      </t-dialog>
    </template>

    <!-- ── 我的申请 ── -->
    <template v-if="activeTab === 'applications'">
      <t-card class="record-card" :bordered="false" :loading="applicationsLoading">
        <t-alert v-if="!applications.length" theme="info" :message="$t('client.taxInvoices.noApplications')" />

        <t-table v-else row-key="id" :data="applications" :columns="applicationColumns">
          <template #amount="{ row }">¥{{ row.amount }}</template>
          <template #status="{ row }">
            <t-tag :theme="statusTheme(row.status)" variant="light">{{ row.status_label || row.status }}</t-tag>
          </template>
          <template #rejectReason="{ row }">
            <span v-if="row.reject_reason" class="tax-invoice-reject">{{ row.reject_reason }}</span>
            <span v-else class="tax-invoice-muted">—</span>
          </template>
          <template #op="{ row }">
            <t-link v-if="row.status === 'pending'" theme="danger" hover="color" @click="cancelApplication(row)">
              {{ $t('client.taxInvoices.cancelAction') }}
            </t-link>
            <span v-else class="tax-invoice-muted">—</span>
          </template>
        </t-table>
      </t-card>
    </template>

    <!-- ── 抬头管理 ── -->
    <template v-if="activeTab === 'titles'">
      <t-card class="record-card" :bordered="false" :loading="titlesLoading">
        <div class="tax-invoice-section__head tax-invoice-section__head--row">
          <div>
            <h2 class="tax-invoice-section__title">{{ $t('client.taxInvoices.titlesTitle') }}</h2>
            <p class="tax-invoice-section__desc">{{ $t('client.taxInvoices.titlesDesc') }}</p>
          </div>
          <t-button theme="primary" variant="outline" @click="openTitleDialog()">
            {{ $t('client.taxInvoices.addTitle') }}
          </t-button>
        </div>

        <t-alert v-if="!titles.length" theme="info" :message="$t('client.taxInvoices.noTitles')" />

        <t-table v-else row-key="id" :data="titles" :columns="titleColumns">
          <template #titleType="{ row }">
            <t-tag :theme="row.title_type === 'company' ? 'primary' : 'default'" variant="light">
              {{ row.title_type_label || row.title_type }}
            </t-tag>
          </template>
          <template #isDefault="{ row }">
            <t-tag v-if="row.is_default" theme="success" variant="light">{{
              $t('client.taxInvoices.isDefault')
            }}</t-tag>
            <span v-else class="tax-invoice-muted">—</span>
          </template>
          <template #op="{ row }">
            <t-space>
              <t-link theme="primary" hover="color" @click="openTitleDialog(row)">
                {{ $t('common.edit') }}
              </t-link>
              <t-link theme="danger" hover="color" @click="removeTitle(row)">
                {{ $t('common.delete') }}
              </t-link>
            </t-space>
          </template>
        </t-table>
      </t-card>

      <!-- 抬头编辑对话框 -->
      <t-dialog
        v-model:visible="titleDialogVisible"
        :header="editingTitleId ? $t('client.taxInvoices.editTitle') : $t('client.taxInvoices.addTitle')"
        :confirm-btn="{ content: $t('common.save'), loading: titleSubmitting }"
        width="640px"
        @confirm="submitTitle"
      >
        <t-form label-align="top">
          <t-form-item :label="$t('client.taxInvoices.fieldTitleType')" required>
            <t-radio-group v-model="titleForm.title_type">
              <t-radio value="company">{{ $t('client.taxInvoices.typeCompany') }}</t-radio>
              <t-radio value="personal">{{ $t('client.taxInvoices.typePersonal') }}</t-radio>
            </t-radio-group>
          </t-form-item>

          <t-form-item :label="$t('client.taxInvoices.fieldCompanyName')" required>
            <t-input
              v-model="titleForm.company_name"
              :placeholder="$t('client.taxInvoices.fieldCompanyNamePlaceholder')"
            />
          </t-form-item>

          <t-form-item v-if="titleForm.title_type === 'company'" :label="$t('client.taxInvoices.fieldTaxNo')" required>
            <t-input v-model="titleForm.tax_no" :placeholder="$t('client.taxInvoices.fieldTaxNoPlaceholder')" />
          </t-form-item>

          <t-form-item :label="$t('client.taxInvoices.fieldBankName')">
            <t-input v-model="titleForm.bank_name" />
          </t-form-item>
          <t-form-item :label="$t('client.taxInvoices.fieldBankAccount')">
            <t-input v-model="titleForm.bank_account" />
          </t-form-item>
          <t-form-item :label="$t('client.taxInvoices.fieldRegisteredAddress')">
            <t-input v-model="titleForm.registered_address" />
          </t-form-item>
          <t-form-item :label="$t('client.taxInvoices.fieldRegisteredPhone')">
            <t-input v-model="titleForm.registered_phone" />
          </t-form-item>
          <t-form-item :label="$t('client.taxInvoices.fieldReceiverEmail')">
            <t-input
              v-model="titleForm.receiver_email"
              :placeholder="$t('client.taxInvoices.fieldReceiverEmailPlaceholder')"
            />
          </t-form-item>

          <t-form-item>
            <t-checkbox v-model="titleForm.is_default">{{ $t('client.taxInvoices.setDefault') }}</t-checkbox>
          </t-form-item>
        </t-form>
      </t-dialog>
    </template>
  </section>
</template>
<script setup lang="ts">
import './index.less';
import '../record-page.less';

import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useI18n } from 'vue-i18n';

import clientApi from '@/api/client';
import type {
  TaxInvoiceApplication,
  TaxInvoiceAvailableInvoice,
  TaxInvoiceAvailablePayload,
  TaxInvoiceTitle,
} from '@/types/client';

defineOptions({ name: 'ClientTaxInvoices' });

const { t } = useI18n();

type TabValue = 'apply' | 'applications' | 'titles';

const activeTab = ref<TabValue>('apply');

// ── 可开票账单 ──
const availableLoading = ref(false);
const available = ref<TaxInvoiceAvailablePayload>({ list: [], total_amount: '0.00', count: 0 });
const selectedInvoiceIds = ref<number[]>([]);

const availableInvoices = computed<TaxInvoiceAvailableInvoice[]>(() => available.value.list ?? []);

const availableColumns = computed(() => [
  { colKey: 'row-select', type: 'multiple' as const, width: 50 },
  { colKey: 'invoice_no', title: t('client.taxInvoices.colInvoiceNo'), width: 180 },
  { colKey: 'type_label', title: t('client.taxInvoices.colType'), width: 100 },
  { colKey: 'product_spec', title: t('client.taxInvoices.colProduct'), ellipsis: true },
  { colKey: 'paid_at', title: t('client.taxInvoices.colPaidAt'), width: 170 },
  { colKey: 'amount', title: t('client.taxInvoices.colAmount'), width: 120, align: 'right' as const },
]);

// ── 申请 ──
const applyDialogVisible = ref(false);
const submitting = ref(false);
const applicationsLoading = ref(false);
const applications = ref<TaxInvoiceApplication[]>([]);
const applyForm = reactive({
  invoice_title_id: undefined as number | undefined,
  invoice_kind: 'normal',
  remark: '',
});

const applicationColumns = computed(() => [
  { colKey: 'application_no', title: t('client.taxInvoices.colApplicationNo'), width: 190 },
  { colKey: 'invoice_kind_label', title: t('client.taxInvoices.fieldKind'), width: 150 },
  { colKey: 'amount', title: t('client.taxInvoices.colAmount'), width: 120, align: 'right' as const },
  { colKey: 'status', title: t('client.taxInvoices.colStatus'), width: 110 },
  { colKey: 'rejectReason', title: t('client.taxInvoices.colRejectReason'), ellipsis: true },
  { colKey: 'created_at', title: t('client.taxInvoices.colCreatedAt'), width: 170 },
  { colKey: 'op', title: t('client.taxInvoices.colOp'), width: 90 },
]);

// ── 抬头 ──
const titlesLoading = ref(false);
const titles = ref<TaxInvoiceTitle[]>([]);
const titleDialogVisible = ref(false);
const titleSubmitting = ref(false);
const editingTitleId = ref<number | null>(null);

const titleForm = reactive({
  title_type: 'company',
  company_name: '',
  tax_no: '',
  bank_name: '',
  bank_account: '',
  registered_address: '',
  registered_phone: '',
  receiver_email: '',
  is_default: false,
});

const titleColumns = computed(() => [
  { colKey: 'titleType', title: t('client.taxInvoices.fieldTitleType'), width: 100 },
  { colKey: 'company_name', title: t('client.taxInvoices.fieldCompanyName'), ellipsis: true },
  { colKey: 'tax_no', title: t('client.taxInvoices.fieldTaxNo'), width: 200 },
  { colKey: 'isDefault', title: t('client.taxInvoices.colIsDefault'), width: 100 },
  { colKey: 'op', title: t('client.taxInvoices.colOp'), width: 120 },
]);

function handleTabChange(value: string | number): void {
  activeTab.value = value as TabValue;
}

function handleSelectChange(keys: Array<string | number>): void {
  selectedInvoiceIds.value = keys.map((key) => Number(key));
}

function titleLabel(title: TaxInvoiceTitle): string {
  const suffix = title.is_default ? ` (${t('client.taxInvoices.isDefault')})` : '';
  return `${title.company_name}${title.tax_no ? ` · ${title.tax_no}` : ''}${suffix}`;
}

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

async function loadAvailable(): Promise<void> {
  availableLoading.value = true;
  try {
    const response = await clientApi.taxInvoiceAvailable();
    available.value = response.data ?? { list: [], total_amount: '0.00', count: 0 };
    selectedInvoiceIds.value = [];
  } catch {
    // 拦截器已提示，这里只保证页面不崩
    available.value = { list: [], total_amount: '0.00', count: 0 };
  } finally {
    availableLoading.value = false;
  }
}

async function loadTitles(): Promise<void> {
  titlesLoading.value = true;
  try {
    const response = await clientApi.taxInvoiceTitles();
    titles.value = response.data?.list ?? [];
  } catch {
    titles.value = [];
  } finally {
    titlesLoading.value = false;
  }
}

async function loadApplications(): Promise<void> {
  applicationsLoading.value = true;
  try {
    const response = await clientApi.taxInvoiceApplications({ page: 1, page_size: 50 });
    applications.value = (response.data?.list ?? []) as unknown as TaxInvoiceApplication[];
  } catch {
    applications.value = [];
  } finally {
    applicationsLoading.value = false;
  }
}

async function openApplyDialog(): Promise<void> {
  if (!titles.value.length) {
    MessagePlugin.warning(t('client.taxInvoices.needTitleFirst'));
    activeTab.value = 'titles';
    return;
  }

  // 默认选中默认抬头，省一次点击
  applyForm.invoice_title_id = titles.value.find((item) => item.is_default)?.id ?? titles.value[0]?.id;
  applyForm.invoice_kind = 'normal';
  applyForm.remark = '';
  applyDialogVisible.value = true;
}

async function submitApplication(): Promise<void> {
  if (!applyForm.invoice_title_id) {
    MessagePlugin.warning(t('client.taxInvoices.fieldTitlePlaceholder'));
    return;
  }
  if (!selectedInvoiceIds.value.length) {
    MessagePlugin.warning(t('client.taxInvoices.selectedCount', { count: 0 }));
    return;
  }

  submitting.value = true;
  try {
    await clientApi.applyTaxInvoice({
      invoice_title_id: applyForm.invoice_title_id,
      invoice_kind: applyForm.invoice_kind,
      invoice_ids: selectedInvoiceIds.value,
      remark: applyForm.remark,
    });
    MessagePlugin.success(t('client.taxInvoices.applySuccess'));
    applyDialogVisible.value = false;
    await Promise.all([loadAvailable(), loadApplications()]);
    activeTab.value = 'applications';
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

async function cancelApplication(row: TaxInvoiceApplication): Promise<void> {
  try {
    await clientApi.cancelTaxInvoiceApplication(row.id);
    MessagePlugin.success(t('client.taxInvoices.cancelSuccess'));
    await Promise.all([loadApplications(), loadAvailable()]);
  } catch {
    // 拦截器已提示
  }
}

function openTitleDialog(title?: TaxInvoiceTitle): void {
  editingTitleId.value = title ? title.id : null;

  titleForm.title_type = title?.title_type ?? 'company';
  titleForm.company_name = title?.company_name ?? '';
  titleForm.tax_no = title?.tax_no ?? '';
  titleForm.bank_name = title?.bank_name ?? '';
  titleForm.bank_account = title?.bank_account ?? '';
  titleForm.registered_address = title?.registered_address ?? '';
  titleForm.registered_phone = title?.registered_phone ?? '';
  titleForm.receiver_email = title?.receiver_email ?? '';
  titleForm.is_default = Boolean(title?.is_default);

  titleDialogVisible.value = true;
}

async function submitTitle(): Promise<void> {
  if (!titleForm.company_name.trim()) {
    MessagePlugin.warning(t('client.taxInvoices.fieldCompanyNamePlaceholder'));
    return;
  }
  if (titleForm.title_type === 'company' && !titleForm.tax_no.trim()) {
    MessagePlugin.warning(t('client.taxInvoices.fieldTaxNoPlaceholder'));
    return;
  }

  titleSubmitting.value = true;
  try {
    const payload = { ...titleForm };

    if (editingTitleId.value) {
      await clientApi.updateTaxInvoiceTitle(editingTitleId.value, payload);
    } else {
      await clientApi.createTaxInvoiceTitle(payload);
    }

    MessagePlugin.success(t('client.taxInvoices.titleSaved'));
    titleDialogVisible.value = false;
    await loadTitles();
  } catch {
    // 拦截器已提示
  } finally {
    titleSubmitting.value = false;
  }
}

async function removeTitle(title: TaxInvoiceTitle): Promise<void> {
  try {
    await clientApi.deleteTaxInvoiceTitle(title.id);
    MessagePlugin.success(t('client.taxInvoices.titleDeleted'));
    await loadTitles();
  } catch {
    // 拦截器已提示
  }
}

onMounted(async () => {
  await Promise.all([loadAvailable(), loadTitles(), loadApplications()]);
});
</script>
