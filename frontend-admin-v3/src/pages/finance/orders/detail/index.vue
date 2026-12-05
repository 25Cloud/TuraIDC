<template>
  <div class="order-detail-page">
    <record-detail-page
      :loading="detailLoading"
      :ready="Boolean(order.id)"
      :back-text="$t('finance.orderDetail.backToList')"
      :eyebrow="$t('finance.orderDetail.eyebrow')"
      :title="fieldValue(order.order_no || order.id)"
      :description="`${$t('finance.orderDetail.serviceIdPrefix')}${serviceIdLabel(order.service)}`"
      :status-label="orderStatusLabel(order.status)"
      :status-theme="orderStatusTheme(order.status)"
      :metrics="summaryMetrics"
      :tabs="tabs"
      :active-tab="activeTab"
      :empty-text="$t('finance.orderDetail.empty')"
      @back="goBack"
      @refresh="loadDetail"
      @update:active-tab="(value) => (activeTab = value)"
    >
      <template #toolbar-actions>
        <t-button variant="outline" @click="printCurrentPage">
          <template #icon><print-icon /></template>
          {{ $t('common.print') }}
        </t-button>
      </template>

      <template #relations>
        <t-button v-if="order.invoice_id" variant="outline" size="small" @click="openInvoiceDetail(order.invoice_id)">
          {{ $t('finance.orderDetail.viewInvoice') }}
        </t-button>
        <t-button v-if="order.user_id" variant="outline" size="small" @click="goUser(router, order.user_id)">
          {{ $t('finance.orderDetail.viewUser') }}
        </t-button>
      </template>

      <template #tab-basic>
        <section class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.orderInfo') }}</h4>
          <div class="detail-kv-grid detail-kv-grid--two">
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.orderNo') }}</span>
              <strong>{{ fieldValue(order.order_no) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.orderType') }}</span>
              <strong>{{ order.type_label || orderTypeLabel(order.type) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.status') }}</span>
              <t-tag :theme="orderStatusTheme(order.status)" variant="light">
                {{ orderStatusLabel(order.status) }}
              </t-tag>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.quantity') }}</span>
              <strong>{{ order.quantity || 1 }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.billingCycle') }}</span>
              <strong>{{ fieldValue(order.billing_cycle) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.orderAmount') }}</span>
              <strong>{{ formatMoney(order.amount) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.discountAmount') }}</span>
              <strong>{{ formatMoney(order.discount) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.paidAmount') }}</span>
              <strong>{{ formatMoney(order.paid_amount) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.paidAt') }}</span>
              <strong>{{ formatDateTime(order.paid_at) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.createdAt') }}</span>
              <strong>{{ formatDateTime(order.created_at) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.updatedAt') }}</span>
              <strong>{{ formatDateTime(order.updated_at) }}</strong>
            </div>
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.traceId') }}</span>
              <strong>{{ fieldValue(order.trace_id) }}</strong>
            </div>
            <div v-if="order.remark" class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.remark') }}</span>
              <strong>{{ order.remark }}</strong>
            </div>
          </div>
        </section>

        <section class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.relatedInfo') }}</h4>
          <div class="detail-kv-grid detail-kv-grid--two">
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.userId') }}</span>
              <button
                type="button"
                class="user-link"
                :disabled="!isEntityId(order.user_id)"
                @click="goUser(router, order.user_id)"
              >
                <strong>{{ order.user_id || '-' }}</strong>
              </button>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.user') }}</span>
              <strong>{{ userName(order.user) }}</strong>
            </div>
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.invoiceNo') }}</span>
              <div class="detail-inline-action">
                <button
                  type="button"
                  class="user-link"
                  :disabled="!isEntityId(order.invoice_id)"
                  @click="openInvoiceDetail(order.invoice_id)"
                >
                  <strong>{{ fieldValue(order.invoice?.invoice_no) }}</strong>
                </button>
              </div>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.invoiceAmount') }}</span>
              <strong>{{ formatMoney(order.invoice?.amount) }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.invoicePaidAt') }}</span>
              <strong>{{ formatDateTime(order.invoice?.paid_at) }}</strong>
            </div>
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.invoiceTraceId') }}</span>
              <strong>{{ fieldValue(order.invoice?.trace_id) }}</strong>
            </div>
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.serviceId') }}</span>
              <button
                type="button"
                class="user-link"
                :disabled="!Number(toRecord(order.service).id || 0)"
                @click="goServiceDetail"
              >
                <strong>{{ serviceIdLabel(order.service) }}</strong>
              </button>
            </div>
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.serviceExpiresAt') }}</span>
              <strong>{{ formatDateTime(order.service?.expires_at) }}</strong>
            </div>
          </div>
        </section>

        <section v-if="couponInfo" class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.couponInfo') }}</h4>
          <div class="detail-kv-grid detail-kv-grid--two">
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.couponCode') }}</span>
              <strong>{{ fieldValue(couponInfo.code) }}</strong>
            </div>
            <div v-if="couponInfo.name" class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.couponName') }}</span>
              <strong>{{ fieldValue(couponInfo.name) }}</strong>
            </div>
            <div v-if="couponInfo.type" class="detail-kv-item">
              <span>{{ $t('finance.orderDetail.type') }}</span>
              <strong>{{ fieldValue(couponInfo.type) }}</strong>
            </div>
            <div v-if="couponInfo.value" class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.faceValue') }}</span>
              <strong>{{ fieldValue(couponInfo.value) }}</strong>
            </div>
          </div>
        </section>
      </template>

      <template #tab-product>
        <section class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.productInfo') }}</h4>
          <div class="detail-kv-grid detail-kv-grid--two">
            <div class="detail-kv-item detail-kv-item--span-2">
              <span>{{ $t('finance.orderDetail.categoryPath') }}</span>
              <strong>{{ fieldValue(order.product_full_path || order.product_name) }}</strong>
            </div>
          </div>
        </section>

        <section v-if="configItems.length" class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.configSnapshot') }}</h4>
          <div class="config-list">
            <div v-for="item in configItems" :key="item.label" class="config-item">
              <span>{{ item.label }}</span>
              <strong>{{ item.value }}</strong>
            </div>
          </div>
        </section>

        <section v-if="pricingItems.length" class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.configPricing') }}</h4>
          <div class="config-list">
            <div v-for="item in pricingItems" :key="item.label" class="config-item">
              <span>{{ item.label }}</span>
              <strong>{{ item.value }}</strong>
            </div>
          </div>
        </section>

        <section v-if="serviceSnapshotItems.length" class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.instanceSnapshot') }}</h4>
          <div class="config-list">
            <div v-for="item in serviceSnapshotItems" :key="item.label" class="config-item">
              <span>{{ item.label }}</span>
              <strong>{{ item.value }}</strong>
            </div>
          </div>
        </section>
      </template>

      <template #tab-payments>
        <section class="order-detail-section">
          <h4>{{ $t('finance.orderDetail.paymentRecords') }}</h4>
          <div class="payment-list">
            <div v-for="payment in payments" :key="String(payment.id || payment.payment_no)" class="payment-item">
              <div class="payment-item__head">
                <div>
                  <span>{{ $t('finance.orderDetail.paymentNo') }}</span>
                  <strong>{{ fieldValue(payment.payment_no) }}</strong>
                </div>
                <t-tag :theme="paymentStatusTheme(payment)" variant="light">{{ paymentStatusLabel(payment) }}</t-tag>
              </div>
              <div class="detail-kv-grid detail-kv-grid--two">
                <div class="detail-kv-item">
                  <span>{{ $t('finance.orderDetail.paymentMethod') }}</span>
                  <strong>{{ fieldValue(payment.gateway) }}</strong>
                </div>
                <div class="detail-kv-item detail-kv-item--span-2">
                  <span>{{ $t('finance.orderDetail.thirdPartyNo') }}</span>
                  <strong>{{ fieldValue(payment.trade_no) }}</strong>
                </div>
                <div class="detail-kv-item">
                  <span>{{ $t('finance.orderDetail.amount') }}</span>
                  <strong>{{ formatMoney(payment.amount) }}</strong>
                </div>
                <div class="detail-kv-item">
                  <span>{{ $t('finance.orderDetail.paidAt') }}</span>
                  <strong>{{ formatDateTime(payment.paid_at || payment.created_at) }}</strong>
                </div>
                <div class="detail-kv-item detail-kv-item--span-2">
                  <span>{{ $t('finance.orderDetail.traceId') }}</span>
                  <strong>{{ fieldValue(payment.trace_id) }}</strong>
                </div>
              </div>
            </div>
          </div>
        </section>
      </template>
    </record-detail-page>

    <invoice-detail-drawer
      v-model:visible="invoiceDrawer.visible"
      :loading="invoiceDrawer.loading"
      :invoice="currentInvoice"
      :payments="invoicePayments"
      :items="invoiceItems"
      :logs="invoiceLogs"
      :status-label="invoiceStatusLabel(currentInvoice.status)"
      :status-theme="invoiceStatusTheme(currentInvoice.status)"
      @close="closeInvoiceDetail"
      @refresh="reloadInvoiceDetail"
      @view-order="(id) => goOrder(router, id)"
      @view-user="(id) => goUser(router, id)"
      @view-service="(id) => viewLinkedService(id)"
    />
  </div>
</template>
<script setup lang="ts">
import './index.less';

import {
  getStatusLabel,
  getStatusTagType,
  INVOICE_STATUS_MAP,
  ORDER_STATUS_MAP,
  ORDER_TYPE_MAP,
  PAYMENT_STATUS_MAP,
  toLabelMap,
  toTagTypeMap,
} from '@shared/statusConfig';
import { PrintIcon } from 'tdesign-icons-vue-next';
import type { TagProps } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import type { InvoiceRecord, OrderRecord } from '@/api/admin';
import { adminApi } from '@/api/admin';
import InvoiceDetailDrawer from '@/components/finance-record-detail/InvoiceDetailDrawer.vue';
import type { RecordDetailMetric, RecordDetailTab } from '@/components/record-detail-page/index.vue';
import RecordDetailPage from '@/components/record-detail-page/index.vue';
import { t } from '@/locales';
import { fieldValue, formatDateTime, formatMoney } from '@/utils/format';
import { printCurrentPage } from '@/utils/print';
import { goOrder, goService, goUser, isEntityId } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminFinanceOrderDetail' });

type ThemeType = NonNullable<TagProps['theme']>;

// 快照字段名来自上游，展示时映射到本地化标签；未收录的字段保持原键名。
const SNAPSHOT_LABEL_KEY_MAP: Record<string, string> = {
  bw: 'snapshotBw',
  in_bw: 'snapshotInBw',
  out_bw: 'snapshotOutBw',
  os: 'snapshotOs',
  area: 'snapshotArea',
  region: 'snapshotRegion',
  node: 'snapshotNode',
  node_group: 'snapshotNodeGroup',
  ip: 'snapshotIpCount',
  ip_num: 'snapshotIpCount',
  ipv6_num: 'snapshotIpCountV6',
  memory: 'snapshotMemory',
  hostname: 'snapshotHostname',
  quantity: 'snapshotQuantity',
  instance_id: 'snapshotInstanceId',
  setup_fee: 'snapshotSetupFee',
  base_amount: 'snapshotBaseAmount',
  total_amount: 'snapshotTotalAmount',
  config_amount: 'snapshotConfigAmount',
  subtotal_amount: 'snapshotSubtotalAmount',
  discount_amount: 'snapshotDiscountAmount',
  amount: 'snapshotAmount',
  price: 'snapshotPrice',
  pricing: 'snapshotPrice',
  items: 'snapshotItems',
  meta: 'snapshotMeta',
  configoption: 'snapshotConfigoption',
  kind: 'snapshotKind',
  mode: 'snapshotMode',
  source_type: 'snapshotSourceType',
  created_by: 'snapshotCreatedBy',
  source: 'snapshotSource',
  remark: 'snapshotRemark',
  target_label: 'snapshotTargetLabel',
  target_service_id: 'snapshotTargetServiceId',
  product_id: 'snapshotProductId',
  product_name: 'snapshotProductName',
  product_full_path: 'snapshotProductFullPath',
  product_path_segments: 'snapshotProductPathSegments',
  first_product_group_name: 'snapshotFirstProductGroupName',
  second_product_group_name: 'snapshotSecondProductGroupName',
  third_product_group_name: 'snapshotThirdProductGroupName',
  billing_cycle: 'snapshotBillingCycle',
  billingcycle: 'snapshotBillingCycle',
  billingcycle_zh: 'snapshotBillingCycle',
  period: 'snapshotBillingCycle',
  renew_service_id: 'snapshotRenewServiceId',
  renew_service_name: 'snapshotRenewServiceName',
  auto_renew: 'snapshotAutoRenew',
  auto_renew_trace_id: 'snapshotAutoRenewTraceId',
  local_renew_amount: 'snapshotLocalRenewAmount',
  upstream_host_id: 'snapshotUpstreamHostId',
  upstream_host_ids: 'snapshotUpstreamHostIds',
  upstream_invoice_id: 'snapshotUpstreamInvoiceId',
  upstream_product_id: 'snapshotUpstreamProductId',
  upstream_product_name: 'snapshotUpstreamProductName',
  upstream_amount: 'snapshotUpstreamAmount',
  upstream_status: 'snapshotUpstreamStatus',
  supports_upstream: 'snapshotSupportsUpstream',
  provider_key: 'snapshotProviderKey',
  supplier_id: 'snapshotSupplierId',
  requested_host: 'snapshotRequestedHost',
  dedicated_ip: 'snapshotDedicatedIp',
  assigned_ips: 'snapshotAssignedIps',
  host_config_option: 'snapshotHostConfigOption',
  connection_secret: 'snapshotConnectionSecret',
  connection_cached_at: 'snapshotConnectionCachedAt',
  last_provisioned_at: 'snapshotLastProvisionedAt',
  last_provision_attempt_at: 'snapshotLastProvisionAttemptAt',
  provision_error: 'snapshotProvisionError',
};

const route = useRoute();
const router = useRouter();
const detailLoading = ref(false);
const order = ref<OrderRecord>({} as OrderRecord);
const activeTab = ref('basic');

const orderStatusLabelMap = toLabelMap(ORDER_STATUS_MAP);
const orderStatusTypeMap = toTagTypeMap(ORDER_STATUS_MAP);
const invoiceStatusLabelMap = toLabelMap(INVOICE_STATUS_MAP);
const invoiceStatusTypeMap = toTagTypeMap(INVOICE_STATUS_MAP);

const invoiceDrawer = reactive({
  visible: false,
  loading: false,
  currentId: 0,
  detail: { invoice: {}, payments: [], items: [], logs: [] } as {
    invoice: InvoiceRecord;
    payments: Record<string, unknown>[];
    items: Record<string, unknown>[];
    logs: Record<string, unknown>[];
  },
});
const payments = computed<Record<string, unknown>[]>(() => {
  const list = (order.value as Record<string, unknown>).payments;
  return Array.isArray(list) ? list : [];
});

const summaryMetrics = computed<RecordDetailMetric[]>(() => [
  { label: t('finance.orderDetail.orderAmount'), value: formatMoney(order.value.amount), primary: true },
  { label: t('finance.orderDetail.paidAmount'), value: formatMoney(order.value.paid_amount) },
  { label: t('finance.orderDetail.createdAt'), value: formatDateTime(order.value.created_at) },
]);

const tabs = computed<RecordDetailTab[]>(() => [
  { value: 'basic', label: t('finance.orderDetail.basicInfo') },
  { value: 'product', label: t('finance.orderDetail.productConfig') },
  { value: 'payments', label: t('finance.orderDetail.paymentRecords'), show: payments.value.length > 0 },
]);

const couponInfo = computed(() => {
  const raw = order.value as Record<string, unknown>;
  const coupon = raw.coupon as Record<string, unknown> | null | undefined;
  const code = String(raw.coupon_code || coupon?.code || '');
  if (!coupon && !code) return null;
  return {
    code,
    name: coupon?.name as string | undefined,
    type: coupon?.type as string | undefined,
    value: coupon?.value as string | undefined,
  };
});

const configItems = computed(() => {
  const snapshot = order.value.config_snapshot;
  if (!snapshot || typeof snapshot !== 'object') return [];
  return flattenSnapshot(snapshot as Record<string, unknown>, configValueLabelMap.value);
});

const pricingItems = computed(() => {
  const snapshot = order.value.config_pricing_snapshot;
  if (!snapshot || typeof snapshot !== 'object') return [];
  return flattenSnapshot(snapshot as Record<string, unknown>);
});

// 实例快照仅在「新购」订单写入，作为开通时实例的存档展示。
const isNewOrder = computed(() => order.value.type === 'new');

const serviceSnapshotItems = computed(() => {
  if (!isNewOrder.value) return [];
  const snapshot = order.value.service_snapshot;
  if (!snapshot || typeof snapshot !== 'object') return [];
  return flattenSnapshot(snapshot as Record<string, unknown>);
});

const configValueLabelMap = computed<Record<string, string>>(() => {
  const snapshot = order.value.config_pricing_snapshot as Record<string, unknown> | null | undefined;
  const items = Array.isArray(snapshot?.items) ? snapshot.items : [];
  return items.reduce(
    (result, item) => {
      const record = toRecord(item);
      const field = String(record.field || '').trim();
      const label = String(
        record.value_label || record.suboption_name || record.option_name || record.value || '',
      ).trim();
      if (field && label) result[field] = label;
      return result;
    },
    {} as Record<string, string>,
  );
});

const currentInvoice = computed(() => invoiceDrawer.detail.invoice || ({} as InvoiceRecord));
const invoicePayments = computed(() => invoiceDrawer.detail.payments || []);
const invoiceLogs = computed(() => invoiceDrawer.detail.logs || []);
const invoiceItems = computed(() => {
  const sceneItems = currentInvoice.value.scene?.items;
  if (Array.isArray(sceneItems)) return sceneItems as Record<string, unknown>[];
  return invoiceDrawer.detail.items || [];
});

function flattenSnapshot(
  obj: Record<string, unknown>,
  valueLabelMap: Record<string, string> = {},
): { label: string; value: string }[] {
  const result: { label: string; value: string }[] = [];
  for (const [key, val] of Object.entries(obj)) {
    if (['unit_setup_fee', 'unit_base_amount', 'unit_total_amount', 'unit_config_amount'].includes(key)) continue;
    if (key.startsWith('_')) continue;
    if (val === null || val === undefined || val === '') continue;
    if (key === 'connection_secret') continue;
    if (key === 'items' && Array.isArray(val)) {
      val.forEach((item, index) => {
        const record = toRecord(item);
        result.push({
          label: snapshotLabel(
            record.label || record.name || record.option_name || record.spec_key || `${key}.${index + 1}`,
          ),
          value: formatSnapshotItem(record),
        });
      });
      continue;
    }
    if (val && typeof val === 'object' && !Array.isArray(val)) {
      const nested = flattenSnapshot(val as Record<string, unknown>, valueLabelMap);
      nested.forEach((item) => result.push({ label: `${snapshotLabel(key)} / ${item.label}`, value: item.value }));
    } else {
      result.push({ label: snapshotLabel(key), value: formatSnapshotValue(valueLabelMap[key] || val, key) });
    }
  }
  return result;
}

function snapshotLabel(value: unknown) {
  const key = String(value || '').trim();
  if (!key) return '-';
  if (key === 'cpu') return 'CPU';
  const labelKey = SNAPSHOT_LABEL_KEY_MAP[key];
  return labelKey ? t(`finance.orderDetail.${labelKey}`) : key;
}

function formatSnapshotItem(record: Record<string, unknown>) {
  const value = fieldValue(
    record.value_label ||
      record.option_value_label ||
      record.suboption_label ||
      record.value ||
      record.option_value ||
      record.suboption_name ||
      record.suboption_name_first ||
      record.option_name_first ||
      record.version ||
      record.label ||
      record.name,
  );
  const amount = record.amount ?? record.total_amount ?? record.price ?? record.pricing ?? record.fee;
  const setupFee = record.setup_fee ?? record.setupfee;
  const parts = [value];
  if (amount !== null && amount !== undefined && amount !== '') {
    parts.push(t('finance.orderDetail.amountWithValue', { amount: formatMoney(amount) }));
  }
  if (setupFee !== null && setupFee !== undefined && setupFee !== '') {
    parts.push(t('finance.orderDetail.setupFeeWithValue', { amount: formatMoney(setupFee) }));
  }
  return parts.join(' / ');
}

function formatSnapshotValue(value: unknown, key = ''): string {
  if (value === null || value === undefined || value === '') return '-';
  if (Array.isArray(value)) {
    return value
      .map((item, index) => {
        if (item && typeof item === 'object')
          return `${index + 1}. ${formatSnapshotItem(item as Record<string, unknown>)}`;
        return fieldValue(item);
      })
      .join('；');
  }
  if (value && typeof value === 'object') {
    const record = value as Record<string, unknown>;
    return Object.entries(record)
      .filter(([, childValue]) => childValue !== null && childValue !== undefined && childValue !== '')
      .map(([childKey, childValue]) => `${snapshotLabel(childKey)}：${formatSnapshotValue(childValue, childKey)}`)
      .join('；');
  }
  const raw = String(value);
  if (['bw', 'in_bw', 'out_bw'].includes(key) && /^\d+(?:\.\d+)?$/.test(raw)) return `${raw} Mbps`;
  if (key === 'memory' && /^\d+(?:\.\d+)?$/.test(raw)) return `${raw} MB`;
  if (['ip_num', 'ipv6_num', 'quantity'].includes(key) && /^\d+(?:\.\d+)?$/.test(raw)) {
    return t('finance.orderDetail.countUnit', { count: raw });
  }
  return raw;
}

async function loadDetail() {
  const id = route.params.id as string;
  if (!id) return;
  detailLoading.value = true;
  try {
    const response = await adminApi.orders.detail(id);
    order.value = response;
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('finance.orderDetail.loadFailed')));
  } finally {
    detailLoading.value = false;
  }
}

function goBack() {
  router.push('/admin/finance/orders');
}

async function openInvoiceDetail(id: unknown) {
  if (!id) return;
  invoiceDrawer.visible = true;
  invoiceDrawer.currentId = Number(id);
  invoiceDrawer.detail = {
    invoice: order.value.invoice ? ({ ...order.value.invoice } as InvoiceRecord) : {},
    payments: [],
    items: [],
    logs: [],
  };
  await reloadInvoiceDetail();
}

async function reloadInvoiceDetail() {
  if (!invoiceDrawer.currentId) return;
  invoiceDrawer.loading = true;
  try {
    const response = await adminApi.invoices.detail(invoiceDrawer.currentId);
    invoiceDrawer.detail = normalizeInvoiceDetail(response, currentInvoice.value);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('finance.orderDetail.loadInvoiceFailed')));
  } finally {
    invoiceDrawer.loading = false;
  }
}

function closeInvoiceDetail() {
  invoiceDrawer.visible = false;
  invoiceDrawer.currentId = 0;
  invoiceDrawer.detail = { invoice: {}, payments: [], items: [], logs: [] };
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

function orderTypeLabel(type: unknown) {
  return ORDER_TYPE_MAP[String(type || '')] || fieldValue(type);
}

function orderStatusLabel(status: unknown) {
  return orderStatusLabelMap[String(status ?? '')] || fieldValue(status);
}

function orderStatusTheme(status: unknown): ThemeType {
  const value = orderStatusTypeMap[String(status ?? '')] || 'default';
  if (value === 'warning' || value === 'success' || value === 'primary' || value === 'danger') return value;
  return 'default';
}

function invoiceStatusLabel(status: unknown) {
  return invoiceStatusLabelMap[String(status ?? '')] || fieldValue(status);
}

function invoiceStatusTheme(status: unknown): ThemeType {
  const value = invoiceStatusTypeMap[String(status ?? '')] || 'default';
  if (value === 'warning' || value === 'success' || value === 'primary' || value === 'danger') return value;
  return 'default';
}

function paymentStatusLabel(payment: Record<string, unknown>) {
  return getStatusLabel(PAYMENT_STATUS_MAP, Number(payment.status));
}

function paymentStatusTheme(payment: Record<string, unknown>): ThemeType {
  const value = getStatusTagType(PAYMENT_STATUS_MAP, Number(payment.status));
  if (value === 'warning' || value === 'success' || value === 'primary' || value === 'danger') return value;
  return 'default';
}

function userName(user: unknown) {
  const record = toRecord(user);
  return fieldValue(record.nickname || record.display_name || record.email);
}

function serviceIdLabel(service: unknown) {
  const record = toRecord(service);
  return fieldValue(record.service_id || record.id);
}

function goServiceDetail() {
  const service = toRecord(order.value.service);
  goService(router, service.id || service.service_id, order.value.user_id || toRecord(order.value.user).id);
}

function viewLinkedService(id: unknown) {
  goService(router, id, order.value.user_id || toRecord(order.value.user).id);
}

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' ? (value as Record<string, unknown>) : {};
}

onMounted(loadDetail);
</script>
