<template>
  <div class="finance-contracts-page">
    <t-tabs v-model="activeTab" class="contract-tabs">
      <t-tab-panel value="contracts" :label="$t('finance.contracts.tabContracts')" />
      <t-tab-panel value="templates" :label="$t('finance.contracts.tabTemplates')" />
    </t-tabs>

    <!-- 合同列表 -->
    <template v-if="activeTab === 'contracts'">
      <t-card :bordered="false">
        <div class="contract-toolbar">
          <t-input
            v-model="filters.keyword"
            clearable
            :placeholder="$t('finance.contracts.searchPlaceholder')"
            class="toolbar-keyword"
            @enter="handleSearch"
            @clear="handleSearch"
          />
          <t-select
            v-model="filters.status"
            clearable
            :placeholder="$t('finance.contracts.allStatus')"
            @change="handleSearch"
          >
            <t-option v-for="item in STATUS_OPTIONS" :key="item.value" :label="item.label" :value="item.value" />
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
              <t-link theme="primary" hover="color" @click="openDetail(row)">
                {{ $t('common.detail') }}
              </t-link>
            </template>
          </t-table>
        </data-state>
      </t-card>
    </template>

    <!-- 模板管理 -->
    <template v-if="activeTab === 'templates'">
      <t-card :bordered="false">
        <div class="contract-toolbar contract-toolbar--between">
          <p class="contract-hint">{{ $t('finance.contracts.templatesHint') }}</p>
          <t-button theme="primary" variant="outline" @click="openTemplateDialog()">
            {{ $t('finance.contracts.addTemplate') }}
          </t-button>
        </div>

        <t-alert v-if="!templates.length" theme="info" :message="$t('finance.contracts.noTemplates')" />

        <t-table v-else row-key="id" :data="templates" :columns="templateColumns">
          <template #enabled="{ row }">
            <t-tag :theme="row.enabled ? 'success' : 'default'" variant="light">
              {{ row.enabled ? $t('finance.contracts.enabled') : $t('finance.contracts.disabled') }}
            </t-tag>
          </template>
          <template #op="{ row }">
            <t-space>
              <t-link theme="primary" hover="color" @click="openTemplateDialog(row)">
                {{ $t('common.edit') }}
              </t-link>
              <t-link theme="danger" hover="color" @click="removeTemplate(row)">
                {{ $t('common.delete') }}
              </t-link>
            </t-space>
          </template>
        </t-table>
      </t-card>
    </template>

    <!-- 合同详情 -->
    <t-drawer
      v-model:visible="detailVisible"
      :header="$t('finance.contracts.detailTitle')"
      size="760px"
      :footer="false"
    >
      <template v-if="detail">
        <t-descriptions :column="2" bordered size="small">
          <t-descriptions-item :label="$t('finance.contracts.colNo')">{{ detail.contract_no }}</t-descriptions-item>
          <t-descriptions-item :label="$t('finance.contracts.colStatus')">
            <t-tag :theme="statusTheme(detail.status)" variant="light">{{ detail.status_label }}</t-tag>
          </t-descriptions-item>
          <t-descriptions-item :label="$t('finance.contracts.colTitle')">{{ detail.title }}</t-descriptions-item>
          <t-descriptions-item :label="$t('finance.contracts.colAmount')">¥{{ detail.amount }}</t-descriptions-item>
          <t-descriptions-item :label="$t('finance.contracts.colSignMethod')">{{
            detail.sign_method_label
          }}</t-descriptions-item>
          <t-descriptions-item :label="$t('finance.contracts.colSignedAt')">{{
            detail.signed_at || '—'
          }}</t-descriptions-item>
        </t-descriptions>

        <h3 class="contract-block-title">{{ $t('finance.contracts.blockContent') }}</h3>
        <pre class="contract-content">{{ detail.content }}</pre>

        <div class="contract-actions">
          <t-button v-if="detail.status === 'draft'" theme="primary" @click="transition(detail, 'pending')">
            {{ $t('finance.contracts.actionSubmitSign') }}
          </t-button>
          <t-button v-if="detail.status === 'pending'" theme="success" @click="openSignDialog(detail)">
            {{ $t('finance.contracts.actionSign') }}
          </t-button>
          <t-button
            v-if="detail.status === 'signed'"
            theme="primary"
            variant="outline"
            @click="transition(detail, 'archived')"
          >
            {{ $t('finance.contracts.actionArchive') }}
          </t-button>
          <t-button v-if="detail.status !== 'voided'" theme="danger" variant="outline" @click="openVoidDialog(detail)">
            {{ $t('finance.contracts.actionVoid') }}
          </t-button>
        </div>
      </template>
    </t-drawer>

    <!-- 模板编辑 -->
    <t-dialog
      v-model:visible="templateDialogVisible"
      :header="editingTemplateId ? $t('finance.contracts.editTemplate') : $t('finance.contracts.addTemplate')"
      :confirm-btn="{ content: $t('common.save'), loading: saving }"
      width="820px"
      @confirm="saveTemplate"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.contracts.fieldTemplateName')" required>
          <t-input v-model="templateForm.name" />
        </t-form-item>
        <t-form-item :label="$t('finance.contracts.fieldTemplateDesc')">
          <t-input v-model="templateForm.description" />
        </t-form-item>
        <t-form-item :label="$t('finance.contracts.fieldTemplateContent')" required>
          <t-textarea v-model="templateForm.content" :autosize="{ minRows: 12, maxRows: 24 }" />
        </t-form-item>
        <t-form-item :label="$t('finance.contracts.fieldPlaceholders')">
          <div class="contract-placeholders">
            <t-tag v-for="item in placeholders" :key="item.key" variant="light">
              {{ item.key }} · {{ item.label }}
            </t-tag>
          </div>
        </t-form-item>
        <t-form-item>
          <t-checkbox v-model="templateForm.enabled">{{ $t('finance.contracts.fieldEnabled') }}</t-checkbox>
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 签署 -->
    <t-dialog
      v-model:visible="signDialogVisible"
      :header="$t('finance.contracts.actionSign')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitSign"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.contracts.fieldSignedBy')" required>
          <t-input v-model="signForm.signed_by" />
        </t-form-item>
        <t-form-item :label="$t('finance.contracts.colSignMethod')">
          <t-radio-group v-model="signForm.sign_method">
            <t-radio value="offline">{{ $t('finance.contracts.signOffline') }}</t-radio>
            <t-radio value="online">{{ $t('finance.contracts.signOnline') }}</t-radio>
          </t-radio-group>
        </t-form-item>
        <t-form-item :label="$t('finance.contracts.fieldSignedFile')">
          <t-input
            v-model="signForm.signed_file_path"
            :placeholder="$t('finance.contracts.fieldSignedFilePlaceholder')"
          />
        </t-form-item>
      </t-form>
    </t-dialog>

    <!-- 作废 -->
    <t-dialog
      v-model:visible="voidDialogVisible"
      :header="$t('finance.contracts.actionVoid')"
      :confirm-btn="{ content: $t('common.confirm'), loading: submitting }"
      @confirm="submitVoid"
    >
      <t-form label-align="top">
        <t-form-item :label="$t('finance.contracts.voidReasonPrompt')" required>
          <t-textarea v-model="voidReason" :autosize="{ minRows: 3 }" />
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

import type { ContractRecord, ContractTemplateRecord } from '@/api/admin/contract';
import contractApi from '@/api/admin/contract';

defineOptions({ name: 'AdminFinanceContracts' });

const { t } = useI18n();

const activeTab = ref<'contracts' | 'templates'>('contracts');

const STATUS_OPTIONS = computed(() => [
  { value: 'draft', label: t('finance.contracts.statusDraft') },
  { value: 'pending', label: t('finance.contracts.statusPending') },
  { value: 'signed', label: t('finance.contracts.statusSigned') },
  { value: 'archived', label: t('finance.contracts.statusArchived') },
  { value: 'voided', label: t('finance.contracts.statusVoided') },
]);

const filters = reactive({ keyword: '', status: '', page: 1, page_size: 20 });
const loading = ref(false);
const loadError = ref('');
const records = ref<ContractRecord[]>([]);
const total = ref(0);

const pagination = computed(() => ({
  current: filters.page,
  pageSize: filters.page_size,
  total: total.value,
  showJumper: true,
}));

const columns = computed(() => [
  { colKey: 'contract_no', title: t('finance.contracts.colNo'), width: 190 },
  { colKey: 'title', title: t('finance.contracts.colTitle'), ellipsis: true },
  { colKey: 'amount', title: t('finance.contracts.colAmount'), width: 120, align: 'right' as const },
  { colKey: 'status', title: t('finance.contracts.colStatus'), width: 110 },
  { colKey: 'signed_at', title: t('finance.contracts.colSignedAt'), width: 170 },
  { colKey: 'created_at', title: t('finance.contracts.colCreatedAt'), width: 170 },
  { colKey: 'op', title: t('finance.contracts.colOp'), width: 90, fixed: 'right' as const },
]);

const templateColumns = computed(() => [
  { colKey: 'name', title: t('finance.contracts.fieldTemplateName'), ellipsis: true },
  { colKey: 'description', title: t('finance.contracts.fieldTemplateDesc'), ellipsis: true },
  { colKey: 'enabled', title: t('finance.contracts.colStatus'), width: 100 },
  { colKey: 'updated_at', title: t('finance.contracts.colUpdatedAt'), width: 170 },
  { colKey: 'op', title: t('finance.contracts.colOp'), width: 130 },
]);

// 详情
const detailVisible = ref(false);
const detail = ref<(ContractRecord & { content: string }) | null>(null);

// 模板
const templates = ref<ContractTemplateRecord[]>([]);
const placeholders = ref<Array<{ key: string; label: string }>>([]);
const templateDialogVisible = ref(false);
const editingTemplateId = ref<number | null>(null);
const saving = ref(false);
const templateForm = reactive({ name: '', description: '', content: '', enabled: true });

// 签署
const signDialogVisible = ref(false);
const submitting = ref(false);
const signForm = reactive({ signed_by: '', sign_method: 'offline', signed_file_path: '' });

// 作废
const voidDialogVisible = ref(false);
const voidReason = ref('');
const voidTarget = ref<ContractRecord | null>(null);

function statusTheme(status: string): 'success' | 'warning' | 'danger' | 'default' {
  switch (status) {
    case 'signed':
    case 'archived':
      return 'success';
    case 'pending':
      return 'warning';
    case 'voided':
      return 'danger';
    default:
      return 'default';
  }
}

async function loadData(): Promise<void> {
  loading.value = true;
  loadError.value = '';
  try {
    const response = await contractApi.list({ ...filters });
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

async function loadTemplates(): Promise<void> {
  try {
    const response = await contractApi.templates();
    templates.value = response.list ?? [];
  } catch {
    templates.value = [];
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

// 详情请求序号：快速切换合同时，先发的请求可能后返回，
// 把上一份合同的内容覆盖到当前抽屉里。签署动作基于 detail.value，
// 覆盖错了就会对错误的合同执行签署。
let detailSeq = 0;

async function openDetail(row: ContractRecord): Promise<void> {
  const seq = ++detailSeq;

  detailVisible.value = true;
  detail.value = null;

  try {
    const response = await contractApi.detail(row.id);
    // 只接受最后一次请求的结果
    if (seq === detailSeq) {
      detail.value = response.contract as ContractRecord & { content: string };
    }
  } catch {
    if (seq === detailSeq) {
      MessagePlugin.error(t('common.listPage.loadFailed'));
    }
  }
}

async function transition(row: ContractRecord, status: string, extra: Record<string, unknown> = {}): Promise<void> {
  try {
    await contractApi.transition(row.id, { status, ...extra });
    MessagePlugin.success(t('finance.contracts.transitionSuccess'));
    await loadData();
    await openDetail(row);
  } catch {
    // 拦截器已提示
  }
}

function openSignDialog(row: ContractRecord): void {
  signForm.signed_by = '';
  signForm.sign_method = 'offline';
  signForm.signed_file_path = '';
  signDialogVisible.value = true;
  detail.value = { ...row, content: detail.value?.content ?? '' };
}

async function submitSign(): Promise<void> {
  if (!detail.value) return;
  if (!signForm.signed_by.trim()) {
    MessagePlugin.warning(t('finance.contracts.fieldSignedBy'));
    return;
  }

  submitting.value = true;
  try {
    await contractApi.transition(detail.value.id, {
      status: 'signed',
      signed_by: signForm.signed_by.trim(),
      sign_method: signForm.sign_method,
      signed_file_path: signForm.signed_file_path.trim(),
    });
    MessagePlugin.success(t('finance.contracts.transitionSuccess'));
    signDialogVisible.value = false;
    await loadData();
    await openDetail(detail.value);
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

/**
 * 作废合同：用页内对话框收集原因，不用 window.prompt。
 */
function openVoidDialog(row: ContractRecord): void {
  voidTarget.value = row;
  voidReason.value = '';
  voidDialogVisible.value = true;
}

async function submitVoid(): Promise<void> {
  if (!voidTarget.value) return;
  if (!voidReason.value.trim()) {
    MessagePlugin.warning(t('finance.contracts.voidReasonPrompt'));
    return;
  }

  submitting.value = true;
  try {
    await contractApi.transition(voidTarget.value.id, {
      status: 'voided',
      void_reason: voidReason.value.trim(),
    });
    MessagePlugin.success(t('finance.contracts.transitionSuccess'));
    voidDialogVisible.value = false;
    await loadData();
    if (detail.value?.id === voidTarget.value.id) {
      await openDetail(voidTarget.value);
    }
  } catch {
    // 拦截器已提示
  } finally {
    submitting.value = false;
  }
}

function openTemplateDialog(row?: ContractTemplateRecord): void {
  editingTemplateId.value = row ? row.id : null;
  templateForm.name = row?.name ?? '';
  templateForm.description = row?.description ?? '';
  templateForm.content = row?.content ?? '';
  templateForm.enabled = row?.enabled ?? true;
  templateDialogVisible.value = true;
}

async function saveTemplate(): Promise<void> {
  if (!templateForm.name.trim() || !templateForm.content.trim()) {
    MessagePlugin.warning(t('finance.contracts.fieldTemplateContent'));
    return;
  }

  saving.value = true;
  try {
    await contractApi.saveTemplate({
      id: editingTemplateId.value,
      ...templateForm,
    });
    MessagePlugin.success(t('finance.contracts.templateSaved'));
    templateDialogVisible.value = false;
    await loadTemplates();
  } catch {
    // 拦截器已提示
  } finally {
    saving.value = false;
  }
}

async function removeTemplate(row: ContractTemplateRecord): Promise<void> {
  try {
    await contractApi.deleteTemplate(row.id);
    MessagePlugin.success(t('finance.contracts.templateDeleted'));
    await loadTemplates();
  } catch {
    // 拦截器已提示
  }
}

onMounted(async () => {
  await Promise.all([loadData(), loadTemplates()]);

  try {
    const response = await contractApi.placeholders();
    placeholders.value = response.list ?? [];
  } catch {
    placeholders.value = [];
  }
});
</script>
