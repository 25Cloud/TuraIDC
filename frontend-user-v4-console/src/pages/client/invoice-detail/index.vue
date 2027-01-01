<template>
  <section class="invoice-pay-page">
    <div class="pay-toolbar">
      <t-button variant="outline" @click="router.push('/client/invoices')">{{ $t('invoiceDetail.back') }}</t-button>
      <div class="pay-toolbar__actions">
        <t-button variant="outline" @click="printCurrentPage">
          <template #icon><print-icon /></template>
          {{ $t('common.print') }}
        </t-button>
        <t-button variant="outline" :loading="loading" @click="loadDetail">
          <template #icon><refresh-icon /></template>
          {{ $t('invoiceDetail.refreshDetail') }}
        </t-button>
        <t-button v-if="showPayActions" theme="danger" variant="outline" :loading="canceling" @click="handleCancel">
          {{ $t('invoiceDetail.cancelInvoice') }}
        </t-button>
      </div>
    </div>

    <t-loading :loading="loading" :text="$t('invoiceDetail.loadingDetail')">
      <template v-if="detail">
        <section class="pay-shell">
          <main class="pay-main-column">
            <t-card v-if="isRenewInvoiceView" class="renew-info-card" :bordered="false">
              <template #title>{{ t('invoiceDetail.renewalInfo') }}</template>

              <div class="renew-service-panel">
                <div>
                  <span>{{ $t('invoiceDetail.renewService') }}</span>
                  <strong>{{ renewServiceName(detail) }}</strong>
                  <p>{{ $t('invoiceDetail.renewDoneTip') }}</p>
                </div>
                <t-button
                  v-if="renewServiceId(detail)"
                  variant="outline"
                  theme="primary"
                  @click="router.push(`/client/services/${renewServiceId(detail)}`)"
                >
                  {{ $t('invoiceDetail.viewService') }}
                </t-button>
              </div>

              <div class="renew-kv-grid">
                <div v-for="item in renewInfoItemsView" :key="item.label" class="renew-kv-item">
                  <span>{{ item.label }}</span>
                  <strong>{{ item.value }}</strong>
                </div>
              </div>

              <section class="renew-flow-section">
                <h4>{{ $t('invoiceDetail.postPayment') }}</h4>
                <div class="renew-flow-list">
                  <div v-for="step in renewFlowItems" :key="step.label" class="renew-flow-item">
                    <span class="renew-flow-item__mark">{{ step.index }}</span>
                    <div>
                      <strong>{{ step.label }}</strong>
                      <p>{{ step.description }}</p>
                    </div>
                  </div>
                </div>
              </section>
            </t-card>

            <t-card v-if="isNewPurchaseInvoice(detail)" class="order-info-card" :bordered="false">
              <template #title>{{ t('invoiceDetail.invoiceInfo') }}</template>
              <div class="order-summary-grid">
                <div class="order-kv-item">
                  <span>{{ $t('invoiceDetail.invoiceNo') }}</span>
                  <strong>{{ detail.invoice_no || '--' }}</strong>
                </div>
                <div class="order-kv-item">
                  <span>{{ $t('invoiceDetail.invoiceType') }}</span>
                  <strong>{{
                    detail.type_label ||
                    (detail.type === 'renew' ? $t('invoiceDetail.typeRenew') : $t('invoiceDetail.typeNew'))
                  }}</strong>
                </div>
                <div class="order-kv-item">
                  <span>{{ $t('invoiceDetail.invoiceAmount') }}</span>
                  <strong>¥{{ formatMoney(detail.amount) }}</strong>
                </div>
                <div class="order-kv-item">
                  <span>{{ $t('invoiceDetail.billingCycleLabel') }}</span>
                  <strong>{{ orderBillingCycle(detail) }}</strong>
                </div>
                <div class="order-kv-item order-summary-grid__wide">
                  <span>{{ $t('invoiceDetail.productPath') }}</span>
                  <strong>{{ productPathView }}</strong>
                </div>
              </div>

              <!-- 机器基础信息：CPU / 内存 / 磁盘 / 带宽 / 网络等 -->
              <div v-if="machineSpecItems.length" class="order-pricing-block">
                <section class="order-section">
                  <h4>{{ $t('invoiceDetail.machineSpec') }}</h4>
                  <div class="spec-grid">
                    <div v-for="item in machineSpecItems" :key="`spec-${item.label}`" class="spec-item">
                      <span class="spec-item__label">{{ item.label }}</span>
                      <strong class="spec-item__value">{{ item.value }}</strong>
                    </div>
                  </div>
                </section>
              </div>

              <div v-if="pricingItemsView.length" class="order-pricing-block">
                <section class="order-section">
                  <h4>{{ $t('invoiceDetail.configPricing') }}</h4>
                  <div class="snapshot-line-list">
                    <div v-for="item in pricingItemsView" :key="`pricing-${item.label}`" class="snapshot-line-item">
                      <span>{{ item.label }}</span>
                      <strong>{{ item.value }}</strong>
                    </div>
                  </div>
                </section>
              </div>
            </t-card>

            <t-card v-if="detail.payment_summary" class="payment-record-card" :bordered="false">
              <template #title>{{ t('invoiceDetail.relatedPaymentsTitle') }}</template>
              <div class="payment-record-grid">
                <div>
                  <span>{{ $t('invoiceDetail.paymentMethod') }}</span>
                  <strong>{{
                    detail.payment_summary.gateway_label ||
                    detail.payment_summary.gateway_key ||
                    detail.payment_summary.gateway ||
                    '--'
                  }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.paymentStatus') }}</span>
                  <strong>{{ resolvePaymentStatusLabel(detail.payment_summary.status) }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.merchantOrderNo') }}</span>
                  <strong>{{ detail.payment_summary.payment_no || '--' }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.thirdPartyOrderNo') }}</span>
                  <strong>{{ detail.payment_summary.trade_no || '--' }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.paymentAmount') }}</span>
                  <strong>¥{{ formatMoney(detail.payment_summary.amount) }}</strong>
                </div>
                <div v-if="hasAppliedBalanceDeduction">
                  <span>{{ $t('invoiceDetail.balanceDeduction') }}</span>
                  <strong>¥{{ appliedDeductionAmountText }}</strong>
                </div>
              </div>
            </t-card>
          </main>

          <aside class="invoice-summary-column">
            <t-card class="invoice-summary-card" :bordered="false">
              <template #title>{{ t('invoiceDetail.summary') }}</template>
              <div class="summary-total">
                <span>{{ $t('invoiceDetail.payableNow') }}</span>
                <strong>¥{{ formatMoney(detail.payable_amount) }}</strong>
              </div>
              <div v-if="sessionExpiresAt" class="summary-session">
                <t-tag variant="outline" theme="primary"
                  >{{ $t('invoiceDetail.sessionDeadline') }} {{ formattedSessionExpiresAt }}</t-tag
                >
                <span class="summary-session__countdown" :class="{ 'is-expired': sessionExpired }">
                  {{ sessionCountdownText }}
                </span>
              </div>
              <div class="summary-list">
                <div>
                  <span>{{ $t('invoiceDetail.invoiceNo') }}</span>
                  <strong>{{ resolveInvoiceNo(detail) }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.invoiceType') }}</span>
                  <strong>{{ detail.type_label || '--' }}</strong>
                </div>
                <div class="summary-status-row">
                  <span>{{ $t('invoiceDetail.status') }}</span>
                  <status-tag
                    class="summary-status-tag"
                    :status-map="INVOICE_STATUS_MAP"
                    :status="Number(detail.status)"
                  />
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.invoiceAmount') }}</span>
                  <strong>¥{{ formatMoney(detail.amount) }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.discountAmount') }}</span>
                  <strong>¥{{ formatMoney(detail.discount) }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.paid') }}</span>
                  <strong>¥{{ formatMoney(detail.paid_amount) }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.createdAt') }}</span>
                  <strong>{{ detail.created_at || '--' }}</strong>
                </div>
                <div>
                  <span>{{ $t('invoiceDetail.dueAt') }}</span>
                  <strong>{{ detail.due_date || '--' }}</strong>
                </div>
              </div>
            </t-card>

            <t-card v-if="showPayActions && hasPayMethods" class="pay-work-card" :bordered="false">
              <div class="pay-work-head">
                <h2>{{ $t('invoiceDetail.choosePaymentTitle') }}</h2>
                <p>{{ $t('invoiceDetail.choosePaymentDesc') }}</p>
              </div>

              <div class="pay-method-list">
                <button
                  v-for="method in payMethods"
                  :key="paymentOptionKey(method)"
                  type="button"
                  class="pay-method-card"
                  :class="{ 'is-active': selectedPayMethod === paymentOptionKey(method) }"
                  :disabled="!canPay || paying"
                  :aria-pressed="selectedPayMethod === paymentOptionKey(method)"
                  :aria-label="method.name"
                  @click="selectPayMethod(paymentOptionKey(method))"
                >
                  <span class="pay-method-card__icon" :class="payMethodToneClass(method)">
                    <img
                      v-if="paymentMethodIconUrl(method)"
                      class="pay-method-icon-image"
                      :src="paymentMethodIconUrl(method)"
                      :alt="method.name || method.label || ''"
                    />
                    <component :is="paymentMethodIcon(method)" v-else />
                  </span>
                  <span class="pay-method-card__text">
                    <strong>{{ method.name || method.label || $t('invoiceDetail.pay') }}</strong>
                    <!-- 第二行放目录里的说明（label），与名称重复时回退到通用提示 -->
                    <small>
                      {{ method.label && method.label !== method.name ? method.label : $t('invoiceDetail.scanToPay') }}
                    </small>
                  </span>
                  <span class="pay-method-card__check">
                    <check-circle-icon v-if="selectedPayMethod === paymentOptionKey(method)" />
                    <span v-else class="pay-method-card__dot" />
                  </span>
                </button>
              </div>

              <div v-if="showBalanceDeductionOption" class="deduction-panel">
                <div class="deduction-panel__head">
                  <strong>{{ $t('invoiceDetail.balanceDeduction') }}</strong>
                  <span>{{ $t('invoiceDetail.maxDeduction') }} ¥{{ autoDeductionAmountText }}</span>
                </div>
                <t-checkbox v-model="allowBalanceDeduction" @change="handleDeductionToggle">
                  {{ $t('invoiceDetail.alipayBalanceHint') }}
                </t-checkbox>
                <div v-if="allowBalanceDeduction" class="deduction-summary">
                  <span>{{ $t('invoiceDetail.currentBalance') }} {{ balanceText }}</span>
                  <span>{{ $t('invoiceDetail.estimatedDeduction') }} ¥{{ autoDeductionAmountText }}</span>
                  <span>{{ $t('invoiceDetail.alipayRemaining') }} ¥{{ estimatedAlipayAmountText }}</span>
                </div>
              </div>

              <div class="pay-actions">
                <t-button
                  v-if="selectedPayMethod === 'balance'"
                  class="pay-actions__primary"
                  theme="primary"
                  size="large"
                  block
                  :loading="paying"
                  :disabled="!canPay"
                  @click="handlePayByBalance"
                >
                  {{ $t('invoiceDetail.confirmBalancePay') }}
                </t-button>
                <t-button
                  v-else-if="selectedPayMethod && selectedPayMethod !== 'free'"
                  class="pay-actions__primary"
                  theme="primary"
                  size="large"
                  block
                  :loading="paying"
                  :disabled="!canPay"
                  @click="handlePayByAlipay"
                >
                  {{
                    allowBalanceDeduction && balanceAmount >= payableAmount
                      ? $t('invoiceDetail.payWithBalance')
                      : $t('invoiceDetail.generateQr', { method: selectedPayMethodName })
                  }}
                </t-button>
                <t-button
                  v-else-if="selectedPayMethod === 'free'"
                  class="pay-actions__primary"
                  theme="primary"
                  size="large"
                  block
                  :loading="paying"
                  :disabled="!canPay"
                  @click="handleSettleZeroAmount"
                >
                  {{ $t('invoiceDetail.zeroAmountConfirm') }}
                </t-button>
                <t-button
                  class="pay-actions__secondary"
                  variant="outline"
                  size="large"
                  block
                  :disabled="paying || loading"
                  @click="loadDetail"
                >
                  {{ $t('invoiceDetail.refreshStatus') }}
                </t-button>
              </div>

              <t-alert v-if="payTip" theme="info" :message="payTip" />
            </t-card>
          </aside>
        </section>
      </template>

      <t-empty v-else :description="$t('invoiceDetail.notFound')" />
    </t-loading>

    <t-dialog
      v-model:visible="alipayDialogVisible"
      :header="$t('invoiceDetail.alipayPay')"
      width="min(24rem, calc(100vw - 2rem))"
      destroy-on-close
    >
      <div class="dialog-qrcode">
        <img
          v-if="alipayQrCode && alipayQrIsImage"
          class="dialog-qrcode-image"
          :src="alipayQrCode"
          :alt="$t('invoiceDetail.alipayPay')"
        />
        <qrcode-vue v-else-if="alipayQrCode" :value="alipayQrCode" :size="240" level="M" :margin="2" render-as="svg" />
      </div>
      <div class="dialog-meta">
        <p>{{ $t('invoiceDetail.amount') }} ¥{{ alipayPayableAmount }}</p>
        <p>{{ $t('invoiceDetail.merchantOrderNo') }} {{ alipayPaymentNo || '--' }}</p>
        <p v-if="alipayQrCode" class="dialog-meta__tip">{{ $t('finance.messages.checkoutAfterScanTip') }}</p>
      </div>
      <template #footer>
        <t-button theme="primary" :loading="polling" :disabled="!alipayPollingReady" @click="pollAlipayStatus(false)">
          {{ t('invoiceDetail.paidRefresh') }}
        </t-button>
      </template>
    </t-dialog>
  </section>
</template>
<script setup lang="ts">
import {
  CheckCircleIcon,
  CreditcardIcon,
  DiscountIcon,
  LogoAlipayFilledIcon,
  LogoWechatpayFilledIcon,
  PrintIcon,
  RefreshIcon,
  WalletIcon,
} from 'tdesign-icons-vue-next';
import { computed, defineAsyncComponent, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const QrcodeVue = defineAsyncComponent(() => import('qrcode.vue'));

import { advanceByBillingCycle } from '@shared/billingCycle';
import { INVOICE_STATUS_MAP } from '@shared/statusConfig';
import StatusTag from '@shared/user-v3/components/StatusTag.vue';

import { formatMoney, resolveInvoiceNo, useInvoiceDetail } from '@/domains/finance/useInvoices';
import { flattenSnapshot, formatBillingCycle, resolvePaymentStatusLabel } from '@/domains/finance/useRecords';
import { t } from '@/locales';
import type { InvoicePaymentMethod, InvoiceRecord } from '@/types/client';
import { printCurrentPage } from '@/utils/print';

const {
  router,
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

/**
 * 上游可能把二维码图片地址直接塞进 qrcode 字段（data:image/… 或 .png 链接）。
 * 那时再用它生成二维码，印出来是一串 URL，用户扫到的是图片地址而不是付款页。
 */
const alipayQrIsImage = computed(
  () => /^data:image\//i.test(alipayQrCode.value) || /\.(?:png|jpe?g|gif|webp|svg)(?:\?|#|$)/i.test(alipayQrCode.value),
);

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
const formattedSessionExpiresAt = computed(() =>
  formatSessionExpiresAt(sessionExpiresTime.value, sessionExpiresAt.value),
);
const sessionRemainingMs = computed(() => (sessionExpiresTime.value ? sessionExpiresTime.value - now.value : 0));
const sessionExpired = computed(() => Boolean(sessionExpiresTime.value) && sessionRemainingMs.value <= 0);
const sessionCountdownText = computed(() => {
  if (!sessionExpiresTime.value) return t('invoiceDetail.sessionRemaining', { countdown: '--' });
  if (sessionRemainingMs.value <= 0) return t('invoiceDetail.sessionExpired');
  return t('invoiceDetail.sessionRemaining', { countdown: formatCountdown(sessionRemainingMs.value) });
});
const renewFlowItems = [
  {
    index: '1',
    label: t('invoiceDetail.renewFlow.completePayment'),
    description: t('invoiceDetail.renewFlow.paymentHint'),
  },
  {
    index: '2',
    label: t('invoiceDetail.renewFlow.runRenewal'),
    description: t('invoiceDetail.renewFlow.renewalHint'),
  },
  {
    index: '3',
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
  return CreditcardIcon;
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
    { label: t('invoiceDetail.renewalCycle'), value: orderBillingCycle(row) },
    { label: t('invoiceDetail.renewalAmount'), value: `¥${formatMoney(row?.amount)}` },
    { label: t('invoiceDetail.renewedExpiry'), value: renewedExpiresAt(row) },
    { label: t('invoiceDetail.payableNow'), value: `¥${formatMoney(row?.payable_amount)}` },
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

onMounted(() => {
  if (sessionExpiresAt.value) startSessionCountdown();
});

onBeforeUnmount(() => {
  stopSessionCountdown();
});
</script>
<style scoped lang="less">
.invoice-pay-page {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  // padding 由 Starter 布局层统一提供
}

.pay-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-m);
}

.pay-toolbar__main {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: center;
  min-width: 0;

  h1 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-large);
    font-weight: 600;
  }

  p {
    margin: 0.125rem 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.pay-toolbar__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  justify-content: flex-end;
}

.payment-overview {
  display: grid;
  grid-template-columns: minmax(18rem, 0.9fr) minmax(24rem, 1.1fr);
  gap: var(--td-comp-margin-l);
  align-items: stretch;
  padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.payment-overview__amount {
  display: grid;
  gap: var(--td-comp-margin-xs);
  align-content: center;
  min-width: 0;

  > span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  > strong {
    color: var(--td-brand-color);
    font-size: 2rem;
    font-weight: 700;
    line-height: 1.1;
  }
}

.overview-status-tag {
  width: fit-content;
  min-width: 4rem;
  justify-content: center;
  font-weight: 600;
  border-radius: 62.4375rem;
}

.overview-session {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-xs);
  align-items: center;
  margin-top: var(--td-comp-margin-xs);
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);

  b {
    display: inline-flex;
    min-height: 1.5rem;
    align-items: center;
    padding: 0 0.5rem;
    color: var(--td-warning-color);
    font-weight: 600;
    font-variant-numeric: tabular-nums;
    background: var(--td-warning-color-light);
    border: thin solid var(--td-warning-color-3);
    border-radius: 62.4375rem;

    &.is-expired {
      color: var(--td-error-color);
      background: var(--td-error-color-light);
      border-color: var(--td-error-color-3);
    }
  }
}

.payment-flow {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--td-comp-margin-s);
}

.payment-flow__item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--td-comp-margin-s);
  align-items: center;
  min-width: 0;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  strong,
  small {
    display: block;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  small {
    margin-top: 0.125rem;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  &.is-active {
    background: var(--td-brand-color-light);
    border-color: var(--td-brand-color);
  }

  &.is-pending {
    color: var(--td-text-color-secondary);
  }
}

.payment-flow__mark {
  display: inline-flex;
  width: 1.75rem;
  height: 1.75rem;
  align-items: center;
  justify-content: center;
  color: var(--td-brand-color);
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: 50%;

  > span {
    width: 0.5rem;
    height: 0.5rem;
    background: currentcolor;
    border-radius: 50%;
  }

  svg {
    width: 1rem;
    height: 1rem;
  }
}

.pay-shell {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(21rem, 24rem);
  gap: var(--td-comp-margin-l);
  align-items: start;
}

.pay-main-column,
.invoice-summary-column,
.invoice-detail-column,
.pay-action-column {
  display: grid;
  gap: var(--td-comp-margin-m);
  min-width: 0;
}

.invoice-summary-column,
.pay-action-column {
  position: sticky;
  top: var(--td-comp-margin-l);
}

.panel-card,
.pay-work-card,
.payment-record-card,
.renew-info-card,
.order-info-card,
.invoice-summary-card {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.panel-heading {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: flex-start;
  margin-bottom: var(--td-comp-margin-m);

  h2 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-medium);
    font-weight: 600;
  }

  p {
    margin: 0.125rem 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.panel-heading__icon {
  display: inline-flex;
  width: 2rem;
  height: 2rem;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  color: var(--td-brand-color);
  background: var(--td-brand-color-light);
  border-radius: var(--td-radius-medium);

  svg {
    width: 1rem;
    height: 1rem;
  }
}

.pay-work-head {
  // 侧栏较窄，标题与说明纵向排布：英文长标题不会再和说明挤在同一行互相折行
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
  margin-bottom: var(--td-comp-margin-m);

  h2 {
    margin: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-medium);
    font-weight: 600;
  }

  p {
    margin: 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.pay-method-list {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr));
  gap: var(--td-comp-margin-s);
}

.pay-method-card {
  position: relative;
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: center;
  justify-content: flex-start;
  min-width: 0;
  min-height: 4.5rem;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  color: var(--td-text-color-primary);
  cursor: pointer;
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  transition:
    border-color 0.2s ease,
    background-color 0.2s ease,
    box-shadow 0.2s ease,
    transform 0.2s ease;

  &:hover:not(:disabled),
  &:focus-visible {
    border-color: var(--td-brand-color);
    box-shadow: 0 0 0 0.1875rem var(--td-brand-color-light);
    outline: 0;
  }

  &:hover:not(:disabled) {
    transform: translateY(-0.0625rem);
  }

  &:disabled {
    color: var(--td-text-color-disabled);
    cursor: not-allowed;
    background: var(--td-bg-color-component-disabled);
  }

  &.is-active {
    background: var(--td-brand-color-light);
    border-color: var(--td-brand-color);
    box-shadow: inset 0 0 0 0.0625rem var(--td-brand-color);
  }
}

.pay-method-card__icon {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: 2.5rem;
  height: 2.5rem;
  color: var(--td-brand-color);
  background: var(--td-brand-color-light);
  border-radius: var(--td-radius-medium);

  svg {
    width: 1.25rem;
    height: 1.25rem;
  }

  .pay-method-icon-image {
    width: 1.5rem;
    height: 1.5rem;
    object-fit: contain;
  }
}

// 渠道品牌色（支付宝蓝 / 微信绿），与充值页口径一致
.pay-method-card__icon.pay-channel-tone--alipay {
  color: #1677ff;
}

.pay-method-card__icon.pay-channel-tone--wechat {
  color: #07c160;
}

.pay-method-card__text {
  display: grid;
  flex: 1 1 auto;
  gap: 0.125rem;
  min-width: 0;
  padding-right: 1.25rem;
  text-align: left;

  strong,
  small {
    display: -webkit-box;
    min-width: 0;
    overflow: hidden;
    -webkit-box-orient: vertical;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    overflow-wrap: anywhere;
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  small {
    -webkit-line-clamp: 1;
    line-clamp: 1;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.pay-method-card__check {
  position: absolute;
  top: var(--td-comp-margin-s);
  right: var(--td-comp-margin-s);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--td-brand-color);
}

.pay-method-card__dot {
  width: 0.75rem;
  height: 0.75rem;
  border: 1px solid var(--td-border-level-2-color);
  border-radius: 50%;
}

.pay-method-card__check svg {
  width: 1.125rem;
  height: 1.125rem;
}

.deduction-panel {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
  margin-top: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
}

.deduction-panel__head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-s);

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.deduction-summary {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s) var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  padding-top: var(--td-comp-paddingTB-s);
  border-top: thin solid var(--td-border-color);
}

.pay-actions {
  display: grid;
  gap: var(--td-comp-margin-s);
  margin-top: var(--td-comp-margin-l);

  :deep(.t-button) {
    width: 100%;
    min-width: 0;
    height: 2.75rem;
    margin-left: 0;
    font-weight: 600;
    border-radius: var(--td-radius-medium);
  }
}

.pay-actions__primary {
  box-shadow: 0 0.125rem 0.5rem rgb(0 82 217 / 18%);

  &:hover:not(:disabled) {
    box-shadow: 0 0.25rem 0.75rem rgb(0 82 217 / 24%);
  }
}

.pay-actions__secondary {
  color: var(--td-text-color-secondary);
}

/* 机器基础信息网格 */
.spec-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr));
  gap: var(--td-comp-margin-s);
}

.spec-item {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  min-width: 0;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-secondarycontainer);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  .spec-item__label {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  .spec-item__value {
    color: var(--td-text-color-primary);
    font: var(--td-font-title-small);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.pay-note-card {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--td-comp-margin-s);
  align-items: flex-start;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  color: var(--td-text-color-secondary);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  > svg {
    width: 1rem;
    height: 1rem;
    margin-top: 0.125rem;
    color: var(--td-brand-color);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  p {
    margin: 0.25rem 0 0;
    font: var(--td-font-body-small);
    line-height: 1.6;
  }
}

.renew-service-panel {
  display: flex;
  gap: var(--td-comp-margin-m);
  align-items: flex-start;
  justify-content: space-between;
  margin-bottom: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  > div {
    min-width: 0;
  }

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    display: block;
    margin-top: var(--td-comp-margin-xxs);
    color: var(--td-text-color-primary);
    font: var(--td-font-title-small);
    font-weight: 600;
    overflow-wrap: anywhere;
  }

  p {
    margin: var(--td-comp-margin-xs) 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
    line-height: 1.6;
  }
}

.renew-kv-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.0625rem;
  overflow: hidden;
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
}

.renew-kv-item {
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: var(--td-comp-margin-xxs);
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.renew-flow-section {
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
  margin-top: var(--td-comp-margin-l);

  h4 {
    position: relative;
    margin: 0;
    padding-left: 0.625rem;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-small);
    font-weight: 600;

    &::before {
      position: absolute;
      top: 0.25rem;
      bottom: 0.25rem;
      left: 0;
      width: 0.1875rem;
      background: var(--td-brand-color);
      border-radius: 3px;
      content: '';
    }
  }
}

.renew-flow-list {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--td-comp-margin-s);
}

.renew-flow-item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: var(--td-comp-margin-s);
  align-items: flex-start;
  min-width: 0;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  p {
    margin: 0.25rem 0 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
    line-height: 1.55;
  }
}

.renew-flow-item__mark {
  display: inline-flex;
  width: 1.5rem;
  height: 1.5rem;
  align-items: center;
  justify-content: center;
  color: var(--td-brand-color);
  font: var(--td-font-body-small);
  font-weight: 600;
  background: var(--td-brand-color-light);
  border: thin solid var(--td-brand-color);
  border-radius: 50%;
}

.invoice-kv-grid,
.order-summary-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.0625rem;
  overflow: hidden;
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
}

.invoice-kv-grid {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.invoice-kv-item,
.order-kv-item {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xxs);
  min-width: 0;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.invoice-kv-item--wide,
.order-summary-grid__wide {
  grid-column: 1 / -1;
}

.product-route-strip {
  display: grid;
  gap: var(--td-comp-margin-xxs);
  margin-bottom: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-title-small);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.order-pricing-block {
  display: grid;
  margin-top: var(--td-comp-margin-l);
  padding-top: var(--td-comp-paddingTB-m);
}

.order-section {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
  min-width: 0;

  h4 {
    position: relative;
    margin: 0;
    padding-left: 0.625rem;
    color: var(--td-text-color-primary);
    font: var(--td-font-title-small);
    font-weight: 600;

    &::before {
      position: absolute;
      top: 0.25rem;
      bottom: 0.25rem;
      left: 0;
      width: 0.1875rem;
      background: var(--td-brand-color);
      border-radius: 3px;
      content: '';
    }
  }
}

.snapshot-line-list {
  display: flex;
  flex-direction: column;
  gap: 0.0625rem;
  overflow: hidden;
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
}

.snapshot-line-item {
  display: grid;
  grid-template-columns: minmax(8rem, 11rem) minmax(0, 1fr);
  gap: var(--td-comp-margin-s);
  align-items: start;
  min-width: 0;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  background: var(--td-bg-color-container);

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

.payment-record-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.0625rem;
  overflow: hidden;
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  div {
    display: flex;
    flex-direction: column;
    gap: var(--td-comp-margin-xxs);
    min-width: 0;
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
    background: var(--td-bg-color-container);
  }

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
    overflow-wrap: anywhere;
  }
}

// 支付记录固定 5 项（含抵扣时 6 项）：奇数个时让末项通栏，避免右下角露出空的网格底色
.payment-record-grid > div:last-child:nth-child(odd) {
  grid-column: 1 / -1;
}

.summary-total {
  display: flex;
  align-items: flex-end;
  justify-content: space-between;
  gap: var(--td-comp-margin-m);
  padding: var(--td-comp-paddingTB-s) 0 var(--td-comp-paddingTB-m);
  border-bottom: thin solid var(--td-border-color);

  span {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    color: var(--td-brand-color);
    font-size: 1.5rem;
    font-weight: 700;
    line-height: 1.15;
  }
}

.summary-session {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-xs);
  align-items: center;
  margin: var(--td-comp-margin-s) 0 var(--td-comp-margin-m);

  :deep(.t-tag) {
    max-width: 100%;
    height: auto;
    min-height: 1.5rem;
    white-space: normal;
  }
}

.summary-session__countdown {
  display: inline-flex;
  align-items: center;
  min-height: 1.5rem;
  padding: 0 0.5rem;
  color: var(--td-warning-color);
  font: var(--td-font-body-small);
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  background: var(--td-warning-color-light);
  border: thin solid var(--td-warning-color-3);
  border-radius: var(--td-radius-small);

  &.is-expired {
    color: var(--td-error-color);
    background: var(--td-error-color-light);
    border-color: var(--td-error-color-3);
  }
}

.summary-list {
  display: grid;
  gap: var(--td-comp-margin-s);

  div {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: var(--td-comp-margin-m);
    min-width: 0;
    min-height: 2rem;
  }

  span {
    flex: 0 0 auto;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }

  strong {
    flex: 1 1 auto;
    min-width: 0;
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 500;
    text-align: right;
    overflow-wrap: anywhere;
  }
}

.summary-status-tag {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  justify-content: center;
  width: fit-content;
  min-width: 4rem;
  height: 1.5rem;
  margin-left: auto;
  padding: 0 0.625rem;
  font-weight: 600;
  line-height: 1;
  text-align: center;
  border-radius: 62.4375rem;
}

.dialog-qrcode {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  min-height: 13rem;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-s);
  /* 二维码跟随弹窗宽度收缩，窄屏不溢出 */
  overflow: hidden;

  :deep(svg) {
    max-width: 100%;
    height: auto;
  }
}

.dialog-qrcode-image {
  max-width: 100%;
  max-height: 15rem;
  object-fit: contain;
  border-radius: calc(var(--td-radius-medium) / 2);
}

.dialog-meta {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
  padding: 0 var(--td-comp-paddingLR-s);
  text-align: center;

  p {
    margin: 0;
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
    word-break: break-all;
  }

  /* 扫码后还要在收银台走一步：这行提示要比金额/单号更醒目一点 */
  .dialog-meta__tip {
    margin-top: var(--td-comp-margin-xs);
    padding: var(--td-comp-paddingTB-xs) var(--td-comp-paddingLR-s);
    border-radius: var(--td-radius-default);
    background: var(--td-bg-color-secondarycontainer);
    color: var(--td-text-color-primary);
    line-height: 1.6;
  }
}

// 桌面双列：视口不足 78rem（1248px）时，主列会被摘要栏（min 21rem）压到 520px 以内，
// 设备规格 / 配置定价 / 单号被迫折成两三行。提前切换单列，摘要与支付卡在上方并排，
// 主信息占满整行；宽度不足 2×21rem 时两卡自然纵向堆叠。
@media (width < 78rem) {
  .pay-shell {
    grid-template-columns: minmax(0, 1fr);
  }

  .invoice-summary-column {
    position: static;
    order: -1;
    grid-template-columns: repeat(auto-fit, minmax(min(21rem, 100%), 1fr));
    align-items: start;
  }
}

@media (width <= 60rem) {
  .payment-overview,
  .payment-flow,
  .pay-shell,
  .pay-method-list,
  .invoice-kv-grid,
  .renew-kv-grid,
  .renew-flow-list,
  .order-summary-grid,
  .payment-record-grid {
    grid-template-columns: 1fr;
  }

  .invoice-summary-column,
  .pay-action-column {
    position: static;
  }
}

@media (width < @screen-sm-rem) {
  .pay-toolbar {
    align-items: flex-start;
    flex-direction: column;
  }

  .pay-toolbar__main {
    align-items: flex-start;
    flex-direction: column;
    gap: var(--td-comp-margin-s);
  }

  .pay-toolbar__actions,
  .pay-actions {
    width: 100%;

    :deep(.t-button) {
      min-width: 0;
      flex: 1 1 10rem;
      margin-left: 0;
    }
  }

  .payment-overview {
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .payment-flow__item {
    padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
  }

  .renew-service-panel {
    align-items: flex-start;
    flex-direction: column;
  }

  .summary-list div {
    display: flex;
    gap: var(--td-comp-margin-s);

    strong {
      text-align: right;
    }
  }

  .summary-status-tag {
    margin-left: auto;
  }

  .snapshot-line-item {
    grid-template-columns: 1fr;
    gap: var(--td-comp-margin-xxs);
  }

  .spec-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (prefers-reduced-motion: reduce) {
  .pay-method-card,
  .payment-flow__item {
    transition: none;

    &:hover:not(:disabled) {
      transform: none;
    }
  }
}
</style>
