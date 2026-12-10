<template>
  <div class="coupon-campaigns-page">
    <t-card :bordered="false">
      <div class="campaigns-filter">
        <t-input
          v-model="filters.keyword"
          clearable
          :placeholder="$t('products.couponCampaigns.searchPlaceholder')"
          @enter="handleSearch"
          @clear="handleSearch"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select
          v-model="filters.status"
          clearable
          :placeholder="$t('products.couponCampaigns.filterStatus')"
          @change="handleSearch"
        >
          <t-option value="1" :label="$t('products.couponCampaigns.statusRunning')" />
          <t-option value="0" :label="$t('products.couponCampaigns.statusStopped')" />
        </t-select>
        <t-button theme="primary" :disabled="!canManage" @click="openCampaignDialog()">
          <template #icon><add-icon /></template>
          {{ $t('products.couponCampaigns.addCampaign') }}
        </t-button>
      </div>

      <div v-if="!isMobile" class="admin-list-toolbar">
        <admin-view-mode-switch inline :mode="viewMode" @change="setViewMode" />
      </div>

      <div v-if="!isMobile && !isCardView" class="table-scroll">
        <t-table row-key="id" :data="campaigns" :columns="columns" :loading="loading" hover table-layout="fixed">
          <template #campaign="{ row }">
            <div class="campaign-main">
              <div class="campaign-title-row">
                <strong>{{ row.name || '-' }}</strong>
                <t-tag size="small" variant="light">{{ $t('products.couponCampaigns.autoIssue') }}</t-tag>
                <t-tag
                  v-if="Number(row.generated_coupon_count || 0) > 0"
                  size="small"
                  theme="default"
                  variant="light"
                  >{{ $t('products.couponCampaigns.generated') }}</t-tag
                >
              </div>
              <span>{{ row.description || $t('products.couponCampaigns.noDescription') }}</span>
            </div>
          </template>

          <template #schedule="{ row }">
            <div class="campaign-meta">
              <strong>{{ row.schedule_text || scheduleText(row) }}</strong>
              <span
                >{{ $t('products.couponCampaigns.nextRunLabel')
                }}{{ row.next_run_at || $t('products.couponCampaigns.notConfigured') }}</span
              >
              <span>{{
                row.valid_duration_hours
                  ? $t('products.couponCampaigns.expireAfterHours', { hours: row.valid_duration_hours })
                  : $t('products.couponCampaigns.neverExpires')
              }}</span>
            </div>
          </template>

          <template #rule="{ row }">
            <div class="campaign-meta">
              <div class="campaign-title-row">
                <t-tag size="small" :theme="row.discount_type === 'fixed' ? 'danger' : 'warning'" variant="light">
                  {{ row.discount_type_label || discountTypeLabel(row.discount_type) }}
                </t-tag>
                <t-tag size="small" theme="primary" variant="light">
                  {{ row.discount_scope_label || discountScopeLabel(row.discount_scope) }}
                </t-tag>
              </div>
              <strong>{{ row.discount_label || formatDiscount(row) }}</strong>
              <span>{{ $t('products.couponCampaigns.issueQuantity', { count: row.issue_quantity || 0 }) }}</span>
              <span>{{ $t('products.couponCampaigns.minSpend', { amount: moneyText(row.min_amount) }) }}</span>
              <span>{{
                row.per_user_limit
                  ? $t('products.couponCampaigns.perUserLimit', { count: row.per_user_limit })
                  : $t('products.couponCampaigns.perUserUnlimited')
              }}</span>
            </div>
          </template>

          <template #latest="{ row }">
            <div class="campaign-meta">
              <span>{{ row.last_dispatched_at || $t('products.couponCampaigns.notDispatched') }}</span>
              <span v-if="row.last_coupon_name"
                >{{ $t('products.couponCampaigns.latestBatchLabel') }}{{ row.last_coupon_name }}</span
              >
              <span v-if="row.last_coupon_code"
                >{{ $t('products.couponCampaigns.couponCodeLabel') }}{{ row.last_coupon_code }}</span
              >
              <span>{{ $t('products.couponCampaigns.totalBatches', { count: row.generated_coupon_count || 0 }) }}</span>
            </div>
          </template>

          <template #status="{ row }">
            <t-tag
              :theme="Number(row.status) === 1 || row.display_status === 'active' ? 'success' : 'default'"
              variant="light"
            >
              {{
                row.display_status_label ||
                (Number(row.status) === 1
                  ? $t('products.couponCampaigns.statusRunning')
                  : $t('products.couponCampaigns.statusStopped'))
              }}
            </t-tag>
          </template>

          <template #updatedAt="{ row }">{{ formatDateTime(row.updated_at) }}</template>

          <template #operation="{ row }">
            <t-space v-if="!isMobile" size="small">
              <t-button
                size="small"
                variant="text"
                theme="primary"
                :disabled="campaignEditDisabled(row)"
                @click="openCampaignDialog(row)"
              >
                {{ $t('products.couponCampaigns.edit') }}
              </t-button>
              <t-button
                size="small"
                variant="text"
                theme="success"
                :loading="isRowRunning(row.id, 'trigger')"
                :disabled="!canManage || Number(row.status) !== 1 || isRowBusy(row.id)"
                @click="handleTrigger(row)"
              >
                {{ $t('products.couponCampaigns.issueNow') }}
              </t-button>
              <t-button
                size="small"
                variant="text"
                :loading="isRowRunning(row.id, 'toggle')"
                :disabled="!canManage || isRowBusy(row.id)"
                @click="handleToggleStatus(row)"
              >
                {{
                  Number(row.status) === 1
                    ? $t('products.couponCampaigns.stopped')
                    : $t('products.couponCampaigns.enabled')
                }}
              </t-button>
              <t-button
                size="small"
                variant="text"
                theme="danger"
                :loading="isRowRunning(row.id, 'delete')"
                :disabled="campaignDeleteDisabled(row)"
                @click="handleDelete(row)"
              >
                {{ $t('products.couponCampaigns.delete') }}
              </t-button>
            </t-space>
            <t-dropdown v-else :options="mobileActionOptions(row)" @click="handleMobileActionHandler(row)">
              <t-button size="small" variant="text">{{ $t('products.couponCampaigns.more') }}</t-button>
            </t-dropdown>
          </template>
        </t-table>
      </div>

      <div v-if="isMobile || isCardView" class="campaign-mobile-list">
        <t-loading :loading="loading" size="small">
          <div
            v-if="campaigns.length"
            class="campaign-mobile-stack"
            :style="isCardView && !isMobile ? ADMIN_CARD_GRID_STYLE : undefined"
          >
            <mobile-record-card
              v-for="row in campaigns"
              :key="row.id"
              :title="row.name || '-'"
              :subtitle="$t('products.couponCampaigns.autoIssue')"
              :description="row.description || ''"
              :status-label="
                row.display_status_label ||
                (Number(row.status) === 1
                  ? $t('products.couponCampaigns.statusRunning')
                  : $t('products.couponCampaigns.statusStopped'))
              "
              :status-theme="Number(row.status) === 1 || row.display_status === 'active' ? 'success' : 'default'"
              :rows="campaignMobileRows(row)"
              :action-options="mobileActionOptions(row)"
              @action="handleCampaignCardAction(row, $event)"
            />
          </div>
          <t-empty v-else-if="!loading" :description="$t('products.couponCampaigns.empty')" />
        </t-loading>
      </div>

      <div v-if="total > 0" class="pagination-row">
        <t-pagination
          :current="page"
          :page-size="pageSize"
          :total="total"
          :page-size-options="[20, 50, 100]"
          show-jumper
          @change="handlePageChange"
        />
      </div>
    </t-card>

    <t-drawer
      v-model:visible="dialogVisible"
      :header="
        form.id ? $t('products.couponCampaigns.editCampaignTitle') : $t('products.couponCampaigns.addCampaignTitle')
      "
      size="820px"
      class="campaign-edit-drawer"
      :close-on-overlay-click="false"
      :footer="false"
      @close="handleDialogClosed"
    >
      <div class="campaign-drawer-shell">
        <t-form ref="formRef" class="campaign-drawer-form" :data="form" :rules="formRules" label-align="top">
          <section class="campaign-drawer-section" :data-title="$t('products.couponCampaigns.sectionBasicInfo')">
            <div class="campaign-form-grid">
              <t-form-item :label="$t('products.couponCampaigns.activityNameLabel')" name="name">
                <t-input
                  v-model="form.name"
                  maxlength="120"
                  :placeholder="$t('products.couponCampaigns.activityNamePlaceholder')"
                />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.weekdaysLabel')" name="weekdays">
                <t-select
                  v-model="form.weekdays"
                  multiple
                  :placeholder="$t('products.couponCampaigns.weekdaysPlaceholder')"
                >
                  <t-option v-for="item in weekdayOptions" :key="item.value" :label="item.label" :value="item.value" />
                </t-select>
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.triggerTimeLabel')" name="trigger_time">
                <t-time-picker
                  v-model="form.trigger_time"
                  clearable
                  format="HH:mm:ss"
                  :placeholder="$t('products.couponCampaigns.triggerTimePlaceholder')"
                />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.issueQuantityLabel')" name="issue_quantity">
                <t-input-number v-model="form.issue_quantity" :min="1" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.statusLabel')" name="status">
                <div class="campaign-switch-line">
                  <span>{{ $t('products.couponCampaigns.stopped') }}</span>
                  <t-switch v-model="form.status" :custom-value="[1, 0]" />
                  <span>{{ $t('products.couponCampaigns.enabled') }}</span>
                </div>
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.sortOrderLabel')" name="sort_order">
                <t-input-number v-model="form.sort_order" :min="0" />
              </t-form-item>
            </div>
          </section>

          <section class="campaign-drawer-section" :data-title="$t('products.couponCampaigns.sectionDiscountRules')">
            <div class="campaign-form-grid">
              <t-form-item :label="$t('products.couponCampaigns.discountTypeLabel')" name="discount_type">
                <t-select v-model="form.discount_type">
                  <t-option value="fixed" :label="$t('products.couponCampaigns.typeFullReduction')" />
                  <t-option value="percentage" :label="$t('products.couponCampaigns.typeDiscount')" />
                </t-select>
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.discountScopeLabel')" name="discount_scope">
                <t-select v-model="form.discount_scope">
                  <t-option value="first_month" :label="$t('products.couponCampaigns.scopeFirstMonth')" />
                  <t-option value="recurring" :label="$t('products.couponCampaigns.scopeRecurring')" />
                  <t-option value="renew" :label="$t('products.couponCampaigns.scopeRenew')" />
                </t-select>
              </t-form-item>
              <t-form-item
                :label="
                  form.discount_type === 'percentage'
                    ? $t('products.couponCampaigns.discountValuePercent')
                    : $t('products.couponCampaigns.discountValueAmount')
                "
                name="discount_value"
              >
                <t-input-number
                  v-model="form.discount_value"
                  :min="0"
                  :max="form.discount_type === 'percentage' ? 100 : 999999999"
                />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.minAmountLabel')" name="min_amount">
                <t-input-number v-model="form.min_amount" :min="0" :decimal-places="2" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.maxDiscountLabel')" name="max_discount_amount">
                <t-input-number v-model="form.max_discount_amount" :min="0" :decimal-places="2" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.validDurationLabel')" name="valid_duration_hours">
                <t-input-number v-model="form.valid_duration_hours" :min="1" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.perUserLimitLabel')" name="per_user_limit">
                <t-input-number v-model="form.per_user_limit" :min="1" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.firstOrderOnlyLabel')" name="first_order_only">
                <t-switch v-model="form.first_order_only" />
              </t-form-item>
            </div>
          </section>

          <section class="campaign-drawer-section" :data-title="$t('products.couponCampaigns.sectionTimeAndScope')">
            <div class="campaign-form-grid">
              <t-form-item
                :label="$t('products.couponCampaigns.billingCyclesLabel')"
                name="billing_cycles"
                class="form-span-2"
              >
                <t-select
                  v-model="form.billing_cycles"
                  multiple
                  clearable
                  :placeholder="$t('products.couponCampaigns.billingCyclesPlaceholder')"
                >
                  <t-option
                    v-for="item in billingCycleOptions"
                    :key="item.value"
                    :label="item.label"
                    :value="item.value"
                  />
                </t-select>
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.productsLabel')" name="product_ids" class="form-span-2">
                <product-binding-tree-select
                  v-model="form.product_ids"
                  mode="batch"
                  :placeholder="$t('products.couponCampaigns.productsPlaceholder')"
                />
              </t-form-item>
            </div>
          </section>

          <section class="campaign-drawer-section" :data-title="$t('products.couponCampaigns.sectionRemark')">
            <div class="campaign-form-grid">
              <t-form-item
                :label="$t('products.couponCampaigns.descriptionLabel')"
                name="description"
                class="form-span-2"
              >
                <t-textarea v-model="form.description" :autosize="{ minRows: 3, maxRows: 5 }" maxlength="255" />
              </t-form-item>
              <t-form-item :label="$t('products.couponCampaigns.remarkLabel')" name="remark" class="form-span-2">
                <t-textarea v-model="form.remark" :autosize="{ minRows: 3, maxRows: 5 }" maxlength="255" />
              </t-form-item>
            </div>
          </section>
        </t-form>

        <div class="campaign-drawer-footer">
          <t-button variant="outline" @click="closeCampaignDrawer">{{
            $t('products.couponCampaigns.cancel')
          }}</t-button>
          <t-button theme="primary" :loading="saving" @click="submitForm">{{
            $t('products.couponCampaigns.save')
          }}</t-button>
        </div>
      </div>
    </t-drawer>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { billingCycleOptions as billingCycleOptionsOf } from '@shared/billingCycle';
import { AddIcon, SearchIcon } from 'tdesign-icons-vue-next';
import type { DropdownOption, FormInstanceFunctions, FormRule, PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';

import type { CouponCampaignPayload, CouponCampaignRecord } from '@/api/admin';
import { adminApi } from '@/api/admin';
import AdminViewModeSwitch from '@/components/admin-view-mode-switch/index.vue';
import MobileRecordCard from '@/components/mobile-record-card/index.vue';
import ProductBindingTreeSelect from '@/components/product-binding-tree-select/index.vue';
import { ADMIN_CARD_GRID_STYLE, useAdminViewMode } from '@/composables/useAdminViewMode';
import { AdminPermissions } from '@/constants/permissions';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { t } from '@/locales';
import { formatDateTime } from '@/utils/format';
import { hasAdminPermission } from '@/utils/permission';
import { errorMessage } from '@/utils/userMessage';

interface CampaignForm {
  id: number | null;
  name: string;
  weekdays: number[];
  trigger_time: string;
  issue_quantity: number;
  valid_duration_hours: number | null;
  discount_type: string;
  discount_scope: string;
  discount_value: number;
  min_amount: number;
  max_discount_amount: number | null;
  billing_cycles: string[];
  product_ids: number[];
  first_order_only: boolean;
  per_user_limit: number | null;
  status: number;
  sort_order: number;
  description: string;
  remark: string;
}

// 与后端 CouponCampaignService::SUPPORTED_BILLING_CYCLE_LABELS 同源（均取自可续费周期白名单）
const billingCycleOptions = billingCycleOptionsOf();

const weekdayOptions = [
  { label: t('products.couponCampaigns.weekdayMon'), value: 1 },
  { label: t('products.couponCampaigns.weekdayTue'), value: 2 },
  { label: t('products.couponCampaigns.weekdayWed'), value: 3 },
  { label: t('products.couponCampaigns.weekdayThu'), value: 4 },
  { label: t('products.couponCampaigns.weekdayFri'), value: 5 },
  { label: t('products.couponCampaigns.weekdaySat'), value: 6 },
  { label: t('products.couponCampaigns.weekdaySun'), value: 0 },
];

const loading = ref(false);
const saving = ref(false);
const dialogVisible = ref(false);
const formRef = ref<FormInstanceFunctions>();
const campaigns = ref<CouponCampaignRecord[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(20);
const rowActionState = reactive<Record<string, string>>({});
const isMobile = useMediaQuery('(max-width: 768px)');
const { mode: viewMode, isCard: isCardView, setMode: setViewMode } = useAdminViewMode('admin-coupon-campaigns', 'list');
const canManage = computed(() => hasAdminPermission(AdminPermissions.COUPON_MANAGE));

const filters = reactive({
  keyword: '',
  status: '',
});

const form = reactive<CampaignForm>(createDefaultForm());

const formRules: Record<string, FormRule[]> = {
  name: [{ required: true, message: t('products.couponCampaigns.nameRequired'), type: 'error' }],
  weekdays: [{ required: true, message: t('products.couponCampaigns.weekdaysRequired'), type: 'error' }],
  trigger_time: [{ required: true, message: t('products.couponCampaigns.triggerTimeRequired'), type: 'error' }],
  issue_quantity: [{ required: true, message: t('products.couponCampaigns.issueQuantityRequired'), type: 'error' }],
  discount_type: [{ required: true, message: t('products.couponCampaigns.discountTypeRequired'), type: 'error' }],
  discount_scope: [{ required: true, message: t('products.couponCampaigns.discountScopeRequired'), type: 'error' }],
  discount_value: [{ required: true, message: t('products.couponCampaigns.discountValueRequired'), type: 'error' }],
};

const columns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'id', title: 'ID', width: 72 },
  { colKey: 'campaign', title: t('products.couponCampaigns.campaignInfo'), minWidth: 260 },
  { colKey: 'schedule', title: t('products.couponCampaigns.scheduleRule'), minWidth: 220 },
  { colKey: 'rule', title: t('products.couponCampaigns.discountRule'), minWidth: 220 },
  { colKey: 'latest', title: t('products.couponCampaigns.latestIssue'), minWidth: 220 },
  { colKey: 'status', title: t('common.status'), width: 110 },
  { colKey: 'updatedAt', title: t('products.couponCampaigns.updatedAt'), minWidth: 170 },
  { colKey: 'operation', title: t('common.action'), width: 210, fixed: 'right' },
];

function createDefaultForm(): CampaignForm {
  return {
    id: null,
    name: '',
    weekdays: [5],
    trigger_time: '18:00:00',
    issue_quantity: 20,
    valid_duration_hours: 48,
    discount_type: 'percentage',
    discount_scope: 'first_month',
    discount_value: 80,
    min_amount: 0,
    max_discount_amount: null,
    billing_cycles: [],
    product_ids: [],
    first_order_only: false,
    per_user_limit: 1,
    status: 1,
    sort_order: 0,
    description: '',
    remark: '',
  };
}

function resetForm() {
  Object.assign(form, createDefaultForm());
}

function handleDialogClosed() {
  formRef.value?.clearValidate?.();
  resetForm();
}

function closeCampaignDrawer() {
  dialogVisible.value = false;
  handleDialogClosed();
}

function campaignEditDisabled(row: CouponCampaignRecord) {
  return !canManage.value || isRowBusy(row.id) || row.can_update === false;
}

function campaignDeleteDisabled(row: CouponCampaignRecord) {
  return !canManage.value || isRowBusy(row.id) || row.can_delete === false;
}

function campaignLockReason(row: CouponCampaignRecord) {
  return String(row.lock_reason || t('products.couponCampaigns.lockedGenerated'));
}

async function loadList() {
  loading.value = true;
  try {
    const response = await adminApi.couponCampaigns.list({
      ...filters,
      page: page.value,
      page_size: pageSize.value,
    });
    campaigns.value = response.list || [];
    total.value = Number(response.total || 0);
  } catch (error) {
    campaigns.value = [];
    total.value = 0;
    MessagePlugin.error(errorMessage(error, t('products.couponCampaigns.loadCampaignsFailed')));
  } finally {
    loading.value = false;
  }
}

async function loadData() {
  await loadList();
}

function handleSearch() {
  page.value = 1;
  loadData();
}

function handlePageChange(data: { current: number; pageSize: number }) {
  page.value = data.current;
  pageSize.value = data.pageSize;
  loadList();
}

async function openCampaignDialog(row?: CouponCampaignRecord) {
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  resetForm();
  if (row) {
    form.id = Number(row.id);
    form.name = String(row.name || '');
    form.weekdays = Array.isArray(row.weekdays) ? row.weekdays.map(Number) : [5];
    form.trigger_time = String(row.trigger_time || '18:00:00');
    form.issue_quantity = Number(row.issue_quantity || 1);
    form.valid_duration_hours =
      row.valid_duration_hours === null || row.valid_duration_hours === undefined
        ? null
        : Number(row.valid_duration_hours || 0);
    form.discount_type = String(row.discount_type || 'fixed');
    form.discount_scope = String(row.discount_scope || 'first_month');
    form.discount_value = Number(row.discount_value_raw ?? row.discount_value ?? 0);
    form.min_amount = Number(row.min_amount_raw ?? row.min_amount ?? 0);
    form.max_discount_amount =
      row.max_discount_amount_raw === null || row.max_discount_amount_raw === undefined
        ? null
        : Number(row.max_discount_amount_raw || 0);
    form.billing_cycles = Array.isArray(row.billing_cycles) ? [...row.billing_cycles] : [];
    form.product_ids = Array.isArray(row.product_ids) ? row.product_ids.map(Number).filter(Boolean) : [];
    form.first_order_only = Boolean(row.first_order_only);
    form.per_user_limit =
      row.per_user_limit === null || row.per_user_limit === undefined ? null : Number(row.per_user_limit || 0);
    form.status = Number(row.status ?? 1);
    form.sort_order = Number(row.sort_order || 0);
    form.description = String(row.description || '');
    form.remark = String(row.remark || '');
  }
  dialogVisible.value = true;
}

function buildPayload(): CouponCampaignPayload {
  return {
    name: form.name.trim(),
    description: form.description.trim() || null,
    weekdays: form.weekdays.map(Number),
    trigger_time: form.trigger_time || null,
    issue_quantity: Number(form.issue_quantity || 0),
    valid_duration_hours: form.valid_duration_hours === null ? null : Number(form.valid_duration_hours || 0),
    discount_type: form.discount_type,
    discount_scope: form.discount_scope,
    discount_value: Number(form.discount_value || 0),
    min_amount: Number(form.min_amount || 0),
    max_discount_amount: form.max_discount_amount === null ? null : Number(form.max_discount_amount || 0),
    billing_cycles: form.billing_cycles,
    product_ids: form.product_ids.map(Number).filter((id) => id > 0),
    first_order_only: Boolean(form.first_order_only),
    per_user_limit: form.per_user_limit === null ? null : Number(form.per_user_limit || 0),
    status: Number(form.status ?? 1),
    sort_order: Number(form.sort_order || 0),
    remark: form.remark.trim() || null,
  };
}

async function submitForm() {
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  const validateResult = await formRef.value?.validate?.();
  if (validateResult !== true) return;
  if (!form.weekdays.length) {
    MessagePlugin.warning(t('products.couponCampaigns.weekdaysRequired'));
    return;
  }
  if (Number(form.discount_value || 0) <= 0) {
    MessagePlugin.warning(t('products.couponCampaigns.discountValuePositive'));
    return;
  }
  if (form.discount_type === 'percentage' && Number(form.discount_value || 0) > 100) {
    MessagePlugin.warning(t('products.couponCampaigns.discountValueTooLarge'));
    return;
  }
  saving.value = true;
  try {
    const payload = buildPayload();
    if (form.id) {
      await adminApi.couponCampaigns.update(form.id, payload);
      MessagePlugin.success(t('products.couponCampaigns.updated'));
    } else {
      await adminApi.couponCampaigns.create(payload);
      MessagePlugin.success(t('products.couponCampaigns.created'));
    }
    dialogVisible.value = false;
    await loadData();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.couponCampaigns.saveCampaignFailed')));
  } finally {
    saving.value = false;
  }
}

function rowKey(rowId: number | string) {
  return String(rowId || '');
}

function isRowRunning(rowId: number | string, action: string) {
  return rowActionState[rowKey(rowId)] === action;
}

function isRowBusy(rowId: number | string) {
  return Boolean(rowActionState[rowKey(rowId)]);
}

async function runRowAction(
  row: CouponCampaignRecord,
  action: string,
  fallbackMessage: string,
  task: () => Promise<void>,
) {
  const key = rowKey(row.id);
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  if (!key || isRowBusy(row.id)) return;
  rowActionState[key] = action;
  try {
    await task();
  } catch (error) {
    MessagePlugin.error(errorMessage(error, fallbackMessage));
  } finally {
    if (rowActionState[key] === action) delete rowActionState[key];
  }
}

function handleTrigger(row: CouponCampaignRecord) {
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  const dialog = DialogPlugin.confirm({
    header: t('products.couponCampaigns.issueNow'),
    body: t('products.couponCampaigns.issueConfirmBody', { name: row.name || row.id }),
    theme: 'warning',
    confirmBtn: t('products.couponCampaigns.confirmIssue'),
    cancelBtn: t('common.cancel'),
    async onConfirm() {
      await runRowAction(row, 'trigger', t('products.couponCampaigns.issueBatchFailed'), async () => {
        await adminApi.couponCampaigns.trigger(row.id);
        MessagePlugin.success(t('products.couponCampaigns.batchIssued'));
        dialog.hide();
        await loadData();
      });
    },
  });
}

async function handleToggleStatus(row: CouponCampaignRecord) {
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  await runRowAction(row, 'toggle', t('products.couponCampaigns.updateStatusFailed'), async () => {
    await adminApi.couponCampaigns.toggleStatus(row.id, Number(row.status) !== 1);
    MessagePlugin.success(t('products.couponCampaigns.statusUpdated'));
    await loadData();
  });
}

function handleDelete(row: CouponCampaignRecord) {
  if (!canManage.value) {
    MessagePlugin.warning(t('products.couponCampaigns.noPermission'));
    return;
  }
  if (row.can_delete === false) {
    MessagePlugin.warning(campaignLockReason(row));
    return;
  }
  const dialog = DialogPlugin.confirm({
    header: t('products.couponCampaigns.deleteCampaignTitle'),
    body: t('products.couponCampaigns.deleteCampaignConfirm', { name: row.name || row.id }),
    theme: 'warning',
    confirmBtn: t('common.confirmDelete'),
    cancelBtn: t('common.cancel'),
    async onConfirm() {
      await runRowAction(row, 'delete', t('products.couponCampaigns.deleteCampaignFailed'), async () => {
        await adminApi.couponCampaigns.delete(row.id);
        MessagePlugin.success(t('products.couponCampaigns.deleted'));
        dialog.hide();
        await loadData();
      });
    },
  });
}

function mobileActionOptions(row: CouponCampaignRecord) {
  return [
    { content: t('products.couponCampaigns.edit'), value: 'edit', disabled: campaignEditDisabled(row) },
    {
      content: t('products.couponCampaigns.issueNow'),
      value: 'trigger',
      disabled: !canManage.value || Number(row.status) !== 1 || isRowBusy(row.id),
    },
    {
      content: Number(row.status) === 1 ? t('products.couponCampaigns.stopped') : t('products.couponCampaigns.enabled'),
      value: 'toggle',
      disabled: !canManage.value || isRowBusy(row.id),
    },
    { content: t('products.couponCampaigns.delete'), value: 'delete', disabled: campaignDeleteDisabled(row) },
  ];
}

function campaignMobileRows(row: CouponCampaignRecord) {
  return [
    { label: t('products.couponCampaigns.scheduleLabel'), value: row.schedule_text || scheduleText(row), strong: true },
    {
      label: t('products.couponCampaigns.discountLabel'),
      value: row.discount_label || formatDiscount(row),
      strong: true,
    },
    {
      label: t('products.couponCampaigns.typeLabel'),
      value: `${row.discount_type_label || discountTypeLabel(row.discount_type)} / ${
        row.discount_scope_label || discountScopeLabel(row.discount_scope)
      }`,
    },
    {
      label: t('products.couponCampaigns.quantity'),
      value: t('products.couponCampaigns.issueQuantityUnit', { count: row.issue_quantity || 0 }),
    },
    {
      label: t('products.couponCampaigns.nextRun'),
      value: row.next_run_at || t('products.couponCampaigns.notConfigured'),
    },
    {
      label: t('products.couponCampaigns.generatedLabel'),
      value: t('products.couponCampaigns.generatedBatches', { count: row.generated_coupon_count || 0 }),
    },
    {
      label: t('products.couponCampaigns.locked'),
      value: campaignLockReason(row),
      show: row.can_update === false || row.can_delete === false,
    },
  ];
}

function handleCampaignCardAction(row: CouponCampaignRecord, action: unknown) {
  handleMobileAction(action, row);
}

function handleMobileActionHandler(row: CouponCampaignRecord) {
  return (data: DropdownOption) => handleMobileAction(data.value, row);
}

function handleMobileAction(action: unknown, row: CouponCampaignRecord) {
  if (action === 'edit') openCampaignDialog(row);
  if (action === 'trigger') handleTrigger(row);
  if (action === 'toggle') handleToggleStatus(row);
  if (action === 'delete') handleDelete(row);
}

function discountTypeLabel(value: unknown) {
  return value === 'percentage'
    ? t('products.couponCampaigns.typeDiscount')
    : t('products.couponCampaigns.typeFullReduction');
}

function discountScopeLabel(value: unknown) {
  const map: Record<string, string> = {
    first_month: t('products.couponCampaigns.scopeFirstMonth'),
    recurring: t('products.couponCampaigns.scopeRecurring'),
    renew: t('products.couponCampaigns.scopeRenew'),
  };
  return map[String(value || '')] || '-';
}

function formatDiscount(row: CouponCampaignRecord) {
  const value = Number(row.discount_value_raw ?? row.discount_value ?? 0);
  return row.discount_type === 'percentage' ? `${value}%` : moneyText(value);
}

function moneyText(value: unknown) {
  return `¥${Number(value || 0).toFixed(2)}`;
}

function scheduleText(row: CouponCampaignRecord) {
  const weekdays = Array.isArray(row.weekdays) ? row.weekdays : [];
  const map = new Map(weekdayOptions.map((item) => [item.value, item.label]));
  const dayText = weekdays.length
    ? weekdays.map((item) => map.get(Number(item)) || item).join(t('products.couponCampaigns.weekdaySeparator'))
    : t('products.couponCampaigns.weekdaysNotConfigured');
  return t('products.couponCampaigns.scheduleSummary', {
    days: dayText,
    time: row.trigger_time || t('products.couponCampaigns.timeNotConfigured'),
  });
}

onMounted(async () => {
  await loadData();
});
</script>
