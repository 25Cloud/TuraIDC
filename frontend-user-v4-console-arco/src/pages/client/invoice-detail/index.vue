<template>
  <finance-detail-layout
    class="invoice-pay-page"
    :title="$t('invoiceDetail.payTitle')"
    :back-to="detail ? `/client/invoices/${detail.id}` : '/client/invoices'"
    :back-label="$t('invoiceDetail.back')"
    :number="detail?.invoice_no"
    :number-label="$t('invoiceDetail.invoiceNo')"
    :refresh-label="$t('invoiceDetail.refreshDetail')"
    :loading-text="$t('invoiceDetail.loadingDetail')"
    :failure-text="$t('finance.messages.invoiceDetailLoadFailed')"
    :loading="loading"
    :busy="paying || canceling"
    :ready="!!detail"
    @refresh="loadDetail"
  >
    <template #status>
      <status-tag v-if="detail" :status-map="INVOICE_STATUS_MAP" :status="Number(detail.status)" />
    </template>
    <template #actions>
      <a-button type="outline" @click="printCurrentPage">
        <template #icon><print-icon /></template>
        {{ $t('common.print') }}
      </a-button>
      <a-button
        v-if="showPayActions && detail?.can_cancel"
        status="danger"
        type="outline"
        :loading="canceling"
        :disabled="paying || loading"
        @click="handleCancel"
      >
        {{ $t('invoiceDetail.cancelInvoice') }}
      </a-button>
    </template>

    <div v-if="detail" class="pay-shell">
      <section class="pay-panel">
        <div class="pay-overview">
          <h2>{{ detail.type_label || $t('invoiceDetail.invoiceInfo') }}</h2>
          <span v-if="isRenewInvoiceView" class="pay-product">{{ renewServiceName(detail) }}</span>
          <span v-else-if="productPathView !== '--'" class="pay-product">{{ productPathView }}</span>
          <div class="summary-total">
            <span>{{ $t('invoiceDetail.payableNow') }}</span>
            <strong>¥{{ formatMoney(detail.payable_amount) }}</strong>
          </div>
        </div>
        <div class="summary-list">
          <span
            >{{ $t('invoiceDetail.invoiceAmount') }} <b>¥{{ formatMoney(detail.amount) }}</b></span
          >
          <span
            >{{ $t('invoiceDetail.discountAmount') }} <b>¥{{ formatMoney(detail.discount) }}</b></span
          >
          <span
            >{{ $t('invoiceDetail.paid') }} <b>¥{{ formatMoney(detail.paid_amount) }}</b></span
          >
          <span v-if="detail.billing_cycle"
            >{{ $t('invoiceDetail.billingCycleLabel') }} <b>{{ orderBillingCycle(detail) }}</b></span
          >
          <span v-if="detail.created_at"
            >{{ $t('invoiceDetail.createdAt') }} <b>{{ detail.created_at }}</b></span
          >
          <span v-if="detail.due_date"
            >{{ $t('invoiceDetail.dueAt') }} <b>{{ detail.due_date }}</b></span
          >
        </div>
        <div v-if="sessionExpiresAt" class="summary-session">
          <span>{{ $t('invoiceDetail.sessionDeadline') }} {{ formattedSessionExpiresAt }}</span>
          <span :class="{ 'is-expired': sessionExpired }">{{ sessionCountdownText }}</span>
        </div>

        <section v-if="showPayActions" class="pay-work">
          <h2>{{ $t('invoiceDetail.choosePaymentTitle') }}</h2>
          <div v-if="hasPayMethods" class="pay-method-list">
            <button
              v-for="method in payMethods"
              :key="paymentOptionKey(method)"
              type="button"
              class="pay-method-card"
              :disabled="paymentDisabled"
              :aria-label="method.name || method.label || $t('invoiceDetail.pay')"
              :aria-pressed="selectedPayMethod === paymentOptionKey(method)"
              @click="selectPayMethod(paymentOptionKey(method))"
            >
              <span class="pay-method-card__icon" :class="payMethodToneClass(method)" aria-hidden="true">
                <img
                  v-if="paymentMethodIconUrl(method)"
                  class="pay-method-icon-image"
                  :src="paymentMethodIconUrl(method)"
                  :alt="method.name || method.label || ''"
                />
                <component :is="paymentMethodIcon(method)" v-else />
              </span>
              <span class="pay-channel-name">
                {{ method.name || method.label || $t('invoiceDetail.pay') }}
                <!-- 第二行放目录里的说明（label），与名称重复时回退到通用提示 -->
                <small>
                  {{ method.label && method.label !== method.name ? method.label : $t('invoiceDetail.scanToPay') }}
                </small>
              </span>
              <check-circle-icon v-if="selectedPayMethod === paymentOptionKey(method)" aria-hidden="true" />
            </button>
          </div>

          <div v-if="showBalanceDeductionOption" class="deduction-panel">
            <div class="deduction-panel__head">
              <strong>{{ $t('invoiceDetail.balanceDeduction') }}</strong>
              <span>{{ $t('invoiceDetail.maxDeduction') }} ¥{{ autoDeductionAmountText }}</span>
            </div>
            <a-checkbox v-model="allowBalanceDeduction" :disabled="paymentDisabled" @change="handleDeductionToggle">
              {{ $t('invoiceDetail.alipayBalanceHint') }}
            </a-checkbox>
            <div v-if="allowBalanceDeduction" class="deduction-summary">
              <span>{{ $t('invoiceDetail.currentBalance') }} {{ balanceText }}</span>
              <span>{{ $t('invoiceDetail.estimatedDeduction') }} ¥{{ autoDeductionAmountText }}</span>
              <span>{{ $t('invoiceDetail.alipayRemaining') }} ¥{{ estimatedAlipayAmountText }}</span>
            </div>
          </div>

          <a-alert v-if="sessionExpired" type="warning">{{ $t('finance.invoice.sessionExpired') }}</a-alert>
          <a-alert v-else-if="!hasPayMethods" type="warning">{{ $t('finance.messages.noPaymentMethod') }}</a-alert>
          <p v-else-if="payTip" class="pay-tip">{{ payTip }}</p>
          <div class="pay-actions">
            <a-button
              v-if="selectedPayMethod === 'balance'"
              type="primary"
              :loading="paying"
              :disabled="paymentDisabled"
              @click="handlePayByBalance"
            >
              {{ $t('invoiceDetail.confirmBalancePay') }}
            </a-button>
            <a-button
              v-else-if="selectedPayMethod === 'free'"
              type="primary"
              :loading="paying"
              :disabled="!canPay"
              @click="handleSettleZeroAmount"
            >
              {{ $t('invoiceDetail.zeroAmountConfirm') }}
            </a-button>
            <a-button
              v-else-if="selectedPayMethod"
              type="primary"
              :loading="paying"
              :disabled="paymentDisabled"
              @click="handlePayByAlipay"
            >
              {{
                allowBalanceDeduction && balanceAmount >= payableAmount
                  ? $t('invoiceDetail.payWithBalance')
                  : $t('invoiceDetail.generateQr', { method: selectedPayMethodName })
              }}
            </a-button>
            <a-button :disabled="paying || loading || canceling" @click="loadDetail">
              {{ $t('invoiceDetail.refreshStatus') }}
            </a-button>
          </div>
        </section>
      </section>

      <details v-if="isRenewInvoiceView" class="pay-panel" open>
        <summary>{{ $t('invoiceDetail.renewalInfo') }}</summary>
        <div class="renew-service">
          <span>{{ $t('invoiceDetail.renewDoneTip') }}</span>
          <router-link v-if="renewServiceId(detail)" :to="`/client/services/${renewServiceId(detail)}`">
            {{ $t('invoiceDetail.viewService') }}
          </router-link>
        </div>
        <dl class="pay-fields">
          <div v-for="item in renewInfoItemsView" :key="item.label">
            <dt>{{ item.label }}</dt>
            <dd>{{ item.value }}</dd>
          </div>
        </dl>
        <h3>{{ $t('invoiceDetail.postPayment') }}</h3>
        <ol class="renew-steps">
          <li v-for="step in renewFlowItems" :key="step.label">
            <strong>{{ step.label }}</strong>
            <p>{{ step.description }}</p>
          </li>
        </ol>
      </details>

      <details
        v-if="isNewPurchaseInvoice(detail) && (machineSpecItems.length || pricingItemsView.length)"
        class="pay-panel"
      >
        <summary>{{ $t('client.orderDetail.configTab') }}</summary>
        <template v-for="group in specGroups" :key="group.title">
          <h3>{{ group.title }}</h3>
          <dl class="pay-fields">
            <div v-for="(item, index) in group.items" :key="index">
              <dt>{{ item.label }}</dt>
              <dd>{{ item.value }}</dd>
            </div>
          </dl>
        </template>
      </details>

      <details v-if="detail.payment_summary" class="pay-panel">
        <summary>{{ $t('invoiceDetail.relatedPaymentsTitle') }}</summary>
        <dl class="pay-fields">
          <div>
            <dt>{{ $t('invoiceDetail.paymentMethod') }}</dt>
            <dd>
              {{
                detail.payment_summary.gateway_label ||
                detail.payment_summary.gateway_key ||
                detail.payment_summary.gateway ||
                '--'
              }}
            </dd>
          </div>
          <div>
            <dt>{{ $t('invoiceDetail.paymentStatus') }}</dt>
            <dd>{{ resolvePaymentStatusLabel(detail.payment_summary.status) }}</dd>
          </div>
          <div>
            <dt>{{ $t('invoiceDetail.merchantOrderNo') }}</dt>
            <dd>{{ detail.payment_summary.payment_no || '--' }}</dd>
          </div>
          <div>
            <dt>{{ $t('invoiceDetail.thirdPartyOrderNo') }}</dt>
            <dd>{{ detail.payment_summary.trade_no || '--' }}</dd>
          </div>
          <div>
            <dt>{{ $t('invoiceDetail.paymentAmount') }}</dt>
            <dd>¥{{ formatMoney(detail.payment_summary.amount) }}</dd>
          </div>
          <div v-if="hasAppliedBalanceDeduction">
            <dt>{{ $t('invoiceDetail.balanceDeduction') }}</dt>
            <dd>¥{{ appliedDeductionAmountText }}</dd>
          </div>
        </dl>
      </details>
    </div>

    <a-modal
      v-model:visible="alipayDialogVisible"
      :title="$t('finance.messages.scanToPay', { method: selectedPayMethodName })"
      width="min(24rem, calc(100vw - 2rem))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('finance.messages.scanToPay', { method: selectedPayMethodName })"
    >
      <div class="dialog-qrcode">
        <qrcode-vue v-if="alipayQrCode" :value="alipayQrCode" :size="180" level="H" render-as="svg" />
      </div>
      <div class="dialog-meta">
        <p>{{ $t('invoiceDetail.amount') }} ¥{{ alipayPayableAmount }}</p>
        <p>{{ $t('invoiceDetail.merchantOrderNo') }} {{ alipayPaymentNo || '--' }}</p>
      </div>
      <template #footer>
        <a-button type="primary" :loading="polling" :disabled="!alipayPollingReady" @click="pollAlipayStatus(false)">
          {{ t('invoiceDetail.paidRefresh') }}
        </a-button>
      </template>
    </a-modal>
  </finance-detail-layout>
</template>
<script setup lang="ts">
import {
  IconAlipayCircle as LogoAlipayFilledIcon,
  IconCheckCircle as CheckCircleIcon,
  IconIdcard as CreditcardIcon,
  IconPrinter as PrintIcon,
  IconSafe as WalletIcon,
  IconTags as DiscountIcon,
  IconWechatpay as LogoWechatpayFilledIcon,
} from '@arco-design/web-vue/es/icon';
import { advanceByBillingCycle } from '@shared/billingCycle';
import { INVOICE_STATUS_MAP } from '@shared/statusConfig';
import { computed, defineAsyncComponent, onBeforeUnmount, ref, watch } from 'vue';

import StatusTag from '@/components/state/StatusTag.vue';
import { formatMoney, useInvoiceDetail } from '@/domains/finance/useInvoices';
import { flattenSnapshot, formatBillingCycle, resolvePaymentStatusLabel } from '@/domains/finance/useRecords';
import { t } from '@/locales';
import type { InvoicePaymentMethod, InvoiceRecord } from '@/types/client';
import { printCurrentPage } from '@/utils/print';

import FinanceDetailLayout from '../FinanceDetailLayout.vue';

const QrcodeVue = defineAsyncComponent(() => import('qrcode.vue'));

const {
  loading,
  canceling,
  paying,
  polling,
  detail,
  selectedPayMethod,
  allowBalanceDeduction,
  alipayDialogVisible,
  alipayQrCode,
  alipayPaymentNo,
  appliedDeductionAmountText,
  hasAppliedBalanceDeduction,
  alipayPayableAmount,
  payMethods,
  hasPayMethods,
  canPay,
  alipayPollingReady,
  balanceAmount,
  payableAmount,
  balanceText,
  autoDeductionAmountText,
  estimatedAlipayAmountText,
  selectedPayMethodName,
  showBalanceDeductionOption,
  showPayActions,
  payTip,
  loadDetail,
  handleCancel,
  handlePayByBalance,
  handleSettleZeroAmount,
  handlePayByAlipay,
  handleDeductionToggle,
  pollAlipayStatus,
  selectPayMethod,
} = useInvoiceDetail();

const now = ref(Date.now());
let sessionCountdownTimer: number | null = null;

const sessionExpiresAt = computed(() => String(detail.value?.payment_security?.expires_at || '').trim());
const sessionExpiresTime = computed(() => parseSessionExpiresTime(sessionExpiresAt.value));

// 记忆化模板函数：避免每秒倒计时 tick（now 变更）触发整模板重算这些纯函数
const isRenewInvoiceView = computed(() => isRenewInvoice(detail.value));
const renewInfoItemsView = computed(() => renewInfoItems(detail.value));
const pricingItemsView = computed(() => pricingItems(detail.value));
const productPathView = computed(() => productPath(detail.value));
// 机器基础信息：优先取定价快照，缺失时回退 config_snapshot（含 cpu/memory/bw/磁盘/网络等原始键值）
const machineSpecItems = computed(() => machineSpecs(detail.value));
const specGroups = computed(() =>
  [
    { title: t('invoiceDetail.machineSpec'), items: machineSpecItems.value },
    { title: t('invoiceDetail.configPricing'), items: pricingItemsView.value },
  ].filter((group) => group.items.length),
);
const formattedSessionExpiresAt = computed(() =>
  formatSessionExpiresAt(sessionExpiresTime.value, sessionExpiresAt.value),
);
const sessionRemainingMs = computed(() => (sessionExpiresTime.value ? sessionExpiresTime.value - now.value : 0));
const sessionExpired = computed(() => Boolean(sessionExpiresTime.value) && sessionRemainingMs.value <= 0);
const paymentDisabled = computed(
  () => !canPay.value || sessionExpired.value || loading.value || paying.value || canceling.value,
);
const sessionCountdownText = computed(() => {
  if (!sessionExpiresTime.value) return t('invoiceDetail.sessionRemaining', { countdown: '--' });
  if (sessionRemainingMs.value <= 0) return t('invoiceDetail.sessionExpired');
  return t('invoiceDetail.sessionRemaining', { countdown: formatCountdown(sessionRemainingMs.value) });
});
const renewFlowItems = [
  {
    label: t('invoiceDetail.renewFlow.completePayment'),
    description: t('invoiceDetail.renewFlow.paymentHint'),
  },
  {
    label: t('invoiceDetail.renewFlow.runRenewal'),
    description: t('invoiceDetail.renewFlow.renewalHint'),
  },
  {
    label: t('invoiceDetail.renewFlow.syncService'),
    description: t('invoiceDetail.renewFlow.syncHint'),
  },
];

function paymentOptionKey(method: InvoicePaymentMethod) {
  return String(method.option_key || method.key || '').trim();
}

function paymentMethodIcon(method: InvoicePaymentMethod) {
  const key = String(method.key || '').trim();
  const paymentType = String(method.payment_type || '').trim();
  // 后端支付方式目录下发的图标令牌优先
  const token = String(method.icon || '').trim();
  if (token === 'alipay') return LogoAlipayFilledIcon;
  if (token === 'wxpay') return LogoWechatpayFilledIcon;
  if (token === 'unionpay' || token === 'card') return CreditcardIcon;
  if (key === 'balance') return WalletIcon;
  if (key === 'alipay' || paymentType === 'alipay') return LogoAlipayFilledIcon;
  if (key === 'wechat' || paymentType === 'wxpay') return LogoWechatpayFilledIcon;
  if (key === 'free' || paymentType === 'free') return DiscountIcon;
  return WalletIcon;
}

/** 图标是 http(s) 地址时用 <img> 渲染（只放行 http(s)，后端已按白名单校验） */
function paymentMethodIconUrl(method: InvoicePaymentMethod) {
  const icon = String(method.icon || '').trim();
  return /^https?:\/\//i.test(icon) ? icon : '';
}

// 支付宝/微信品牌图标用官方品牌色区分渠道
function payMethodToneClass(method: InvoicePaymentMethod) {
  const key = String(method.key || '').trim();
  const paymentType = String(method.payment_type || '').trim();
  const token = String(method.icon || '').trim();
  if (token === 'alipay') return 'pay-channel-tone--alipay';
  if (token === 'wxpay') return 'pay-channel-tone--wechat';
  if (key === 'alipay' || paymentType === 'alipay') return 'pay-channel-tone--alipay';
  if (key === 'wechat' || paymentType === 'wxpay') return 'pay-channel-tone--wechat';
  return '';
}

function serviceRecord(row: InvoiceRecord | null | undefined) {
  return row?.service || null;
}

function isNewPurchaseInvoice(row: InvoiceRecord | null | undefined) {
  const type = String(row?.type || '').toLowerCase();
  return ['new', 'normal'].includes(type);
}

function isRenewInvoice(row: InvoiceRecord | null | undefined) {
  const type = String(row?.type || '').toLowerCase();
  return type === 'renew';
}

function productPath(row: InvoiceRecord | null | undefined) {
  return (
    row?.product_full_path ||
    row?.combined_display_name ||
    row?.product_display_name ||
    row?.product_spec_display ||
    '--'
  );
}

function orderBillingCycle(row: InvoiceRecord | null | undefined) {
  return formatBillingCycle(row?.billing_cycle);
}

function renewServiceId(row: InvoiceRecord | null | undefined) {
  return Number(serviceRecord(row)?.id || row?.service_id || 0);
}

function renewServiceName(row: InvoiceRecord | null | undefined) {
  const service = serviceRecord(row);
  const serviceId = renewServiceId(row);
  const productName = productPath(row);
  return (
    service?.name ||
    (productName !== '--' ? productName : '') ||
    (serviceId > 0 ? t('invoiceDetail.serviceHash', { id: serviceId }) : '--')
  );
}

function currentExpiresAt(row: InvoiceRecord | null | undefined) {
  const service = serviceRecord(row);
  return service?.expires_at || '--';
}

function renewedExpiresAt(row: InvoiceRecord | null | undefined) {
  const current = currentExpiresAt(row);
  const currentTime = current === '--' ? 0 : parseSessionExpiresTime(String(current));
  const baseTime = currentTime > Date.now() ? currentTime : Date.now();
  // 周期推进与后端 BillingCycle::advance() 同口径；一次性/免费/未知周期不产生新到期
  const renewed = advanceByBillingCycle(baseTime, row?.billing_cycle);
  if (!renewed) return currentTime ? formatSessionExpiresAt(baseTime, '--') : '--';

  return formatSessionExpiresAt(renewed.getTime(), '--');
}

function renewInfoItems(row: InvoiceRecord | null | undefined) {
  const serviceId = renewServiceId(row);
  return [
    { label: t('invoiceDetail.serviceId'), value: serviceId > 0 ? `#${serviceId}` : '--' },
    { label: t('invoiceDetail.currentExpiry'), value: currentExpiresAt(row) },
    { label: t('invoiceDetail.renewedExpiry'), value: renewedExpiresAt(row) },
  ];
}

function pricingItems(row: InvoiceRecord | null | undefined) {
  return flattenSnapshot(row?.config_pricing_snapshot);
}

// 机器基础信息：直接读原始快照（不经过 flattenSnapshot，避免丢 field 字段、避免拼接「金额 ¥0.00」尾巴）
const MACHINE_SPEC_FIELD_ORDER = [
  'area',
  'cpu',
  'memory',
  'system_disk_size',
  'data_disk_size',
  'bw',
  'bandwidth',
  'network_type',
  'ip_num',
  'os',
  'traffic',
];

// 只存 i18n key，翻译在 machineSpecLabel() 里做：模块级常量存译好的文案时，切换语言不会重新求值
const MACHINE_SPEC_FALLBACK_LABEL_KEYS: Record<string, string> = {
  area: 'invoiceDetail.specs.area',
  cpu: 'invoiceDetail.specs.cpu',
  memory: 'invoiceDetail.specs.memory',
  system_disk_size: 'invoiceDetail.specs.systemDisk',
  data_disk_size: 'invoiceDetail.specs.dataDisk',
  bw: 'invoiceDetail.specs.bandwidth',
  bandwidth: 'invoiceDetail.specs.bandwidth',
  network_type: 'invoiceDetail.specs.networkType',
  ip_num: 'invoiceDetail.specs.independentIp',
  os: 'invoiceDetail.specs.os',
  traffic: 'invoiceDetail.specs.traffic',
};

function machineSpecLabel(field: string) {
  const key = MACHINE_SPEC_FALLBACK_LABEL_KEYS[field];
  return key ? t(key) : '';
}

// 金额汇总类字段不属于「机器基础信息」
const MACHINE_SPEC_AMOUNT_FIELDS = new Set([
  'quantity',
  'setup_fee',
  'base_amount',
  'total_amount',
  'config_amount',
  'unit_setup_fee',
  'unit_base_amount',
  'unit_total_amount',
  'unit_config_amount',
]);

function toRecord(value: unknown): Record<string, unknown> {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

// 原始值兜底格式化：内存按 MB 转 G，带宽补 Mbps，IP 数补量词
function formatSpecValue(field: string, value: string) {
  const text = String(value ?? '').trim();
  if (!text) return '';

  if (/^\d+$/.test(text)) {
    const num = Number(text);
    if (field === 'memory' && num >= 1024) {
      const gb = num / 1024;
      return `${Number.isInteger(gb) ? gb : gb.toFixed(1)}G`;
    }
    if (field === 'bw' || field === 'bandwidth') return `${num}Mbps`;
    if (field === 'ip_num') return t('common.countUnit', { count: num });
  }

  return text;
}

/**
 * 机器基础信息取值优先级：
 * 1. config_pricing_snapshot.items —— 带 label + value_label，展示最友好
 * 2. config_snapshot —— 原始键值（cpu=4 / memory=4000），带单位兜底格式化
 */
function machineSpecs(row: InvoiceRecord | null | undefined) {
  const result: Array<{ label: string; value: string }> = [];
  const seenFields = new Set<string>();
  const seenLabels = new Set<string>();

  const push = (field: string, label: string, value: string) => {
    const cleanField = field.trim();
    const cleanLabel = label.trim();
    const cleanValue = value.trim();
    if (!cleanLabel || !cleanValue || cleanValue === '--') return;
    // 展示层面同一标签只保留首次出现的一条，避免区域/网络类型等重复罗列
    if (seenLabels.has(cleanLabel)) return;
    if (cleanField && seenFields.has(cleanField)) return;
    if (cleanField) seenFields.add(cleanField);
    seenLabels.add(cleanLabel);
    result.push({ label: cleanLabel, value: cleanValue });
  };

  // 1. 定价快照的 items
  const pricing = toRecord(row?.config_pricing_snapshot);
  const pricingItemsRaw = Array.isArray(pricing.items) ? pricing.items : [];
  pricingItemsRaw.forEach((raw) => {
    const item = toRecord(raw);
    const field = String(item.field ?? '').trim();
    if (MACHINE_SPEC_AMOUNT_FIELDS.has(field)) return;
    const label = String(item.label ?? '').trim() || machineSpecLabel(field) || field;
    const value = String(item.value_label ?? item.value ?? '').trim();
    push(field, label, value);
  });

  // 2. 原始配置快照兜底（补齐定价快照未覆盖的字段）
  const rawSnapshot = toRecord(row?.config_snapshot);
  MACHINE_SPEC_FIELD_ORDER.forEach((field) => {
    if (seenFields.has(field)) return;
    const label = machineSpecLabel(field);
    if (!label) return;
    push(field, label, formatSpecValue(field, String(rawSnapshot[field] ?? '')));
  });

  return result;
}

function parseSessionExpiresTime(value: string) {
  if (!value) return 0;
  const direct = Date.parse(value);
  if (Number.isFinite(direct)) return direct;
  const normalized = value.replace(/-/g, '/').replace('T', ' ');
  const fallback = Date.parse(normalized);
  return Number.isFinite(fallback) ? fallback : 0;
}

function formatSessionExpiresAt(timestamp: number, fallback: string) {
  if (!timestamp) return fallback || '--';
  const date = new Date(timestamp);
  const pad = (num: number) => String(num).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())} ${pad(date.getHours())}:${pad(
    date.getMinutes(),
  )}:${pad(date.getSeconds())}`;
}

function formatCountdown(value: number) {
  const totalSeconds = Math.max(0, Math.floor(value / 1000));
  const days = Math.floor(totalSeconds / 86400);
  const hours = Math.floor((totalSeconds % 86400) / 3600);
  const minutes = Math.floor((totalSeconds % 3600) / 60);
  const seconds = totalSeconds % 60;
  const timeText = [hours, minutes, seconds].map((item) => String(item).padStart(2, '0')).join(':');
  return days > 0 ? t('invoiceDetail.daysCountdown', { days, time: timeText }) : timeText;
}

function startSessionCountdown() {
  if (sessionCountdownTimer !== null) return;
  sessionCountdownTimer = window.setInterval(() => {
    now.value = Date.now();
  }, 1000);
}

function stopSessionCountdown() {
  if (sessionCountdownTimer === null) return;
  window.clearInterval(sessionCountdownTimer);
  sessionCountdownTimer = null;
}

watch(
  sessionExpiresAt,
  (value) => {
    now.value = Date.now();
    if (value) {
      startSessionCountdown();
    } else {
      stopSessionCountdown();
    }
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  stopSessionCountdown();
});
</script>
<style scoped lang="less">
.pay-shell {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  gap: var(--fs-content-inset);
  margin-top: var(--fs-content-inset);
  font-variant-numeric: tabular-nums;
}

.pay-panel {
  padding: var(--fs-content-inset);
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);

  h2,
  summary {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    line-height: 24px;
  }
  h3 {
    margin: 20px 0 12px;
    font-size: 14px;
    line-height: 22px;
  }
  summary {
    cursor: pointer;
  }
}

.pay-overview,
.summary-list,
.summary-session,
.pay-actions,
.renew-service {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px 24px;
}

.pay-overview {
  gap: 10px 16px;
}
.pay-product {
  flex: 1 1 260px;
  color: var(--color-text-2);
}
.summary-total {
  display: flex;
  align-items: baseline;
  gap: 12px;
  margin-left: auto;
  color: var(--color-text-2);

  strong {
    font-size: 26px;
    line-height: 34px;
    color: rgb(var(--orange-6));
    font-weight: 600;
  }
}

.summary-list,
.summary-session,
.renew-service {
  margin-top: 12px;
  color: var(--color-text-2);
  b {
    margin-left: 6px;
    font-weight: 400;
    color: var(--color-text-1);
  }
}

.summary-session span:last-child {
  color: rgb(var(--orange-6));
}
.summary-session .is-expired:last-child {
  color: rgb(var(--danger-6));
}

.pay-work {
  display: grid;
  gap: 16px;
  margin-top: 20px;
  padding-top: 20px;
  border-top: 1px solid var(--color-border-2);
}

.pay-method-list {
  // 卡片按可用宽度自动分栏：宽屏铺满整行，平板 3 列，手机单列，不再按固定 200px 留出大片空白
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(11.5rem, 100%), 1fr));
  gap: 12px;
}

.pay-method-card {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  min-height: 52px;
  padding: 10px 14px;
  border: 1px solid var(--color-border-3);
  background: var(--color-bg-2);
  color: var(--color-text-1);
  font: 14px / 22px var(--fs-font-family);
  text-align: start;
  cursor: pointer;
  transition:
    border-color 0.2s,
    background-color 0.2s;

  &:hover:not(:disabled),
  &[aria-pressed='true'] {
    border-color: rgb(var(--primary-6));
  }
  &[aria-pressed='true'] {
    background: var(--color-primary-light-1);
  }
  &:disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }
  > .arco-icon {
    margin-inline-start: auto;
    color: rgb(var(--primary-6));
    flex: none;
  }
  &:focus-visible {
    outline: 2px solid rgb(var(--primary-6));
    outline-offset: 2px;
  }
}

.pay-channel-name {
  min-width: 0;
  overflow-wrap: anywhere;

  small {
    display: block;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 18px;
  }
}

.pay-method-card__icon {
  display: inline-flex;
  font-size: 22px;
  color: rgb(var(--primary-6));

  .pay-method-icon-image {
    width: 1.5rem;
    height: 1.5rem;
    object-fit: contain;
  }

  &.pay-channel-tone--alipay {
    color: #1677ff;
  }
  &.pay-channel-tone--wechat {
    color: #07c160;
  }
}

.deduction-panel {
  display: grid;
  gap: 10px;
  padding: 12px;
  background: var(--color-fill-1);
  color: var(--color-text-2);
}

.deduction-panel__head {
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: 4px 16px;

  strong {
    color: var(--color-text-1);
    font-size: 14px;
    font-weight: 600;
    line-height: 22px;
  }
}

.deduction-summary {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 24px;
  padding-top: 10px;
  border-top: 1px solid var(--color-border-2);
}
.pay-actions {
  gap: 10px;
}
.pay-tip,
.renew-steps p {
  color: var(--color-text-2);
  margin: 0;
}
.renew-service a {
  color: rgb(var(--primary-6));
}
.renew-steps {
  // ol 变成 flex 后浏览器不再绘制列表序号，这里用计数器补回 1/2/3 步骤标记
  counter-reset: renew-step;
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  padding-left: 0;
  margin: 0;
  list-style: none;
}
.renew-steps li {
  flex: 1 1 200px;
  min-width: 0;
  padding-inline-end: 16px;
  counter-increment: renew-step;

  &::before {
    margin-inline-end: 6px;
    color: var(--color-text-2);
    font-variant-numeric: tabular-nums;
    content: counter(renew-step) '.';
  }
}

.pay-fields {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(310px, 100%), 1fr));
  gap: 12px 20px;
  margin: 16px 0 0;
  line-height: 22px;

  div {
    display: grid;
    grid-template-columns: 35% minmax(0, 1fr);
    gap: 12px;
  }
  dt {
    color: var(--color-text-2);
  }
  dd {
    margin: 0;
  }
}

.dialog-qrcode {
  display: grid;
  place-items: center;
}
.dialog-qrcode svg {
  padding: 12px;
  background: #fff;
}
.dialog-meta {
  text-align: center;
  overflow-wrap: anywhere;
}

@media (width < 768px) {
  .summary-total {
    order: -1;
    width: 100%;
    justify-content: space-between;
  }
  .summary-list,
  .summary-session {
    gap: 8px 16px;
  }
  .pay-actions :deep(.arco-btn) {
    height: auto;
    max-width: 100%;
    white-space: normal;
  }
  .pay-panel summary {
    display: list-item;
    line-height: 44px;
  }
  details.pay-panel {
    padding-block: 4px;
  }
  details[open].pay-panel {
    padding-bottom: 16px;
  }
  .renew-service a {
    line-height: 44px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .pay-method-card {
    transition: none;
  }
}
</style>
