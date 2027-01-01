import { getStatusLabel, INVOICE_STATUS_MAP, INVOICE_TYPE_MAP, toSelectOptions } from '@shared/statusConfig';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref, shallowRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type {
  ClientFinanceListParams,
  InvoiceAlipayPaymentPayload,
  InvoiceListSummary,
  InvoicePaymentMethod,
  InvoicePaymentSecurity,
  InvoiceRecord,
} from '@/types/client';
import { reportRequestError } from '@/utils/error';
import { formatMoney } from '@/utils/format';

import { resolveQuickDateRange } from './dateFilters';

export type PayMethodKey = string;

export const INVOICE_STATUS_OPTIONS = toSelectOptions(INVOICE_STATUS_MAP, false);

export const INVOICE_TYPE_OPTIONS = [
  'new',
  'renew',
  'upgrade',
  'recharge',
  'deduction',
  'referral_credit',
  'manual',
].map((value) => ({
  label: INVOICE_TYPE_MAP[value] || value,
  value,
}));

function normalizeText(value: unknown) {
  if (typeof value === 'string') return value.trim();
  if (typeof value === 'number') return String(value);
  return '';
}

function getErrorMessage(error: unknown, fallback: string) {
  return error instanceof Error && error.message ? error.message : fallback;
}

function pickText(...values: unknown[]) {
  for (const value of values) {
    const text = normalizeText(value);
    if (text) return text;
  }

  return '--';
}

function resolveSummaryField(
  row: InvoiceRecord | null | undefined,
  field: keyof NonNullable<InvoiceRecord['summary']> | string,
) {
  const summary = row?.summary;
  if (!summary || typeof summary !== 'object' || Array.isArray(summary)) {
    return '';
  }

  return normalizeText(summary[field]);
}

function hasProductBinding(row: InvoiceRecord | null | undefined) {
  return Number(row?.product?.id || row?.product_id || 0) > 0;
}

function normalizeTypeFilter(value: unknown) {
  const rawTypes = Array.isArray(value) ? value : String(value || '').split(',');
  return rawTypes
    .map((item) => normalizeText(item))
    .filter(Boolean)
    .join(',');
}

export { formatMoney };

export function normalizeMoney(value: unknown) {
  const amount = Number(value || 0);
  if (!Number.isFinite(amount)) return 0;
  return Math.max(0, Math.round(amount * 100) / 100);
}

export function resolveInvoiceTitle(row: InvoiceRecord | null | undefined) {
  if (hasProductBinding(row)) {
    return pickText(
      row?.product_spec_display,
      row?.combined_display_name,
      row?.product_display_name,
      resolveSummaryField(row, 'headline'),
      row?.type_label,
    );
  }

  return pickText(
    row?.combined_display_name,
    row?.product_display_name,
    resolveSummaryField(row, 'headline'),
    row?.type_label,
  );
}

export function resolveInvoiceSubtitle(row: InvoiceRecord | null | undefined) {
  const title = resolveInvoiceTitle(row);
  const combinedDisplayName = normalizeText(row?.combined_display_name);
  const productDisplayName = normalizeText(row?.product_display_name);

  if (hasProductBinding(row)) {
    return pickText(
      combinedDisplayName !== title ? combinedDisplayName : '',
      productDisplayName !== title ? productDisplayName : '',
      resolveSummaryField(row, 'subheadline'),
      resolveSummaryField(row, 'remark'),
      row?.type_label,
    );
  }

  return pickText(
    row?.product_spec_display,
    resolveSummaryField(row, 'subheadline'),
    resolveSummaryField(row, 'remark'),
    row?.type_label,
  );
}

export function resolveInvoiceNo(row: InvoiceRecord | null | undefined) {
  return normalizeText(row?.invoice_no) || `#${row?.id || 0}`;
}

export function resolveInvoiceStatusLabel(rowOrStatus: InvoiceRecord | number | string | null | undefined) {
  if (rowOrStatus && typeof rowOrStatus === 'object') {
    return getStatusLabel(INVOICE_STATUS_MAP, Number(rowOrStatus.status));
  }

  return getStatusLabel(INVOICE_STATUS_MAP, Number(rowOrStatus));
}

export function isPayableInvoice(row: InvoiceRecord | null | undefined) {
  const status = Number(row?.status);
  return status === 0 || status === 3;
}

// 新购实例可能由队列异步创建：支付成功后有限次退避轮询，避免跳到尚不存在的实例 ID。
const SERVICE_PROVISIONING_RETRY_DELAYS = [1000, 1500, 2000, 2500, 3000, 3000, 3000, 3000];

function toPositiveId(value: unknown) {
  const id = Number(value || 0);
  return Number.isSafeInteger(id) && id > 0 ? id : 0;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return value && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function resolveInvoiceKind(row: unknown) {
  const record = asRecord(row);
  if (!record) return '';
  const order = asRecord(record.order);
  const type = String(record.type || order?.type || '')
    .trim()
    .toLowerCase();
  return type === 'normal' ? 'new' : type;
}

function resolveInvoiceOrderId(row: unknown) {
  const record = asRecord(row);
  if (!record) return 0;
  const order = asRecord(record.order);
  return toPositiveId(record.order_id || order?.id);
}

/**
 * 账单已关联的实例 ID：续费/升级账单建单时即带 service_id；
 * 新购账单本地实例创建后体现在 order.service_id（或 service_snapshot.instance_id）。
 */
function resolveLinkedServiceId(row: unknown) {
  const record = asRecord(row);
  if (!record) return 0;
  const service = asRecord(record.service);
  const order = asRecord(record.order);
  const orderService = asRecord(order?.service);
  const configSnapshot = asRecord(record.config_snapshot);
  const orderConfigSnapshot = asRecord(order?.config_snapshot);
  const pricingMeta = asRecord(asRecord(record.config_pricing_snapshot)?.meta);

  return toPositiveId(
    record.service_id ||
      service?.id ||
      service?.instance_id ||
      order?.service_id ||
      orderService?.id ||
      orderService?.instance_id ||
      configSnapshot?.renew_service_id ||
      orderConfigSnapshot?.renew_service_id ||
      pricingMeta?.service_id,
  );
}

function waitForRetry(delayMs: number) {
  return new Promise<void>((resolve) => {
    window.setTimeout(resolve, delayMs);
  });
}

function coercePayMethodKey(value: unknown): PayMethodKey {
  return String(value || '').trim();
}

function payMethodOptionKey(method: InvoicePaymentMethod | null | undefined) {
  const optionKey = normalizeText(method?.option_key);
  if (optionKey) return optionKey;

  return normalizeText(method?.key);
}

function resolveListPayload(response: unknown) {
  const payload = (
    response as { data?: InvoiceRecord[] | { list?: InvoiceRecord[]; total?: number } } | null | undefined
  )?.data;
  return {
    list: payload && !Array.isArray(payload) && Array.isArray(payload.list) ? payload.list : [],
    total: payload && !Array.isArray(payload) ? Number(payload.total || 0) : 0,
  };
}

export function useInvoiceList(options: { fixedTypes?: unknown; pageSize?: number } = {}) {
  const router = useRouter();
  const route = useRoute();
  const loading = ref(false);
  const summaryLoading = ref(false);
  const canceling = ref(false);
  const list = shallowRef<InvoiceRecord[]>([]);
  const listError = ref('');
  const total = ref(0);
  const summary = shallowRef<InvoiceListSummary>({});
  const detailVisible = ref(false);
  const routeDetailId = ref(0);
  const currentRow = shallowRef<InvoiceRecord | null>(null);
  const filters = reactive({
    page: 1,
    page_size: Number(options.pageSize || 10),
    keyword: '',
    status: '' as string | number,
    type: '',
    start_date: '',
    end_date: '',
    quickFilter: '' as string,
  });

  const showTypeSelector = computed(() => !normalizeTypeFilter(options.fixedTypes));

  function buildParams() {
    const fixedTypes = normalizeTypeFilter(options.fixedTypes);
    const params: ClientFinanceListParams = {
      page: filters.page,
      page_size: filters.page_size,
    };
    if (normalizeText(filters.keyword)) params.keyword = normalizeText(filters.keyword);
    if (filters.status !== '' && filters.status !== null && filters.status !== undefined)
      params.status = filters.status;
    if (fixedTypes) {
      params.type = fixedTypes;
    } else if (normalizeText(filters.type)) {
      params.type = normalizeText(filters.type);
    }
    if (filters.start_date) params.start_date = filters.start_date;
    if (filters.end_date) params.end_date = filters.end_date;
    return params;
  }

  async function loadSummary() {
    summaryLoading.value = true;
    try {
      const res = await clientApi.invoicesSummary(buildParams());
      summary.value = res.data || {};
    } catch {
      summary.value = {};
    } finally {
      summaryLoading.value = false;
    }
  }

  async function loadList() {
    loading.value = true;
    try {
      listError.value = '';
      const res = await clientApi.invoices(buildParams());
      const payload = resolveListPayload(res);
      list.value = payload.list;
      total.value = payload.total;
    } catch (error: unknown) {
      list.value = [];
      total.value = 0;
      listError.value = getErrorMessage(error, t('finance.messages.invoiceListLoadFailed'));
      MessagePlugin.error(listError.value);
    } finally {
      loading.value = false;
    }
  }

  async function loadData() {
    await Promise.allSettled([loadSummary(), loadList()]);
  }

  function handleSearch() {
    filters.page = 1;
    void loadData();
  }

  function handlePageSizeChange() {
    filters.page = 1;
    void loadList();
  }

  function applyQuickFilter(key: string) {
    filters.quickFilter = key;
    filters.page = 1;
    filters.status = '';
    filters.type = '';
    filters.start_date = '';
    filters.end_date = '';

    if (key === 'pending') {
      filters.status = 0;
    }
    const range = resolveQuickDateRange(key);
    filters.start_date = range.start_date || '';
    filters.end_date = range.end_date || '';
    void loadData();
  }

  function normalizeInvoiceId(value: unknown) {
    const raw = Array.isArray(value) ? value[0] : value;
    const id = Number(raw || 0);
    return Number.isFinite(id) && id > 0 ? id : 0;
  }

  async function openDetailById(invoiceId: number) {
    if (!invoiceId) return;
    routeDetailId.value = invoiceId;
    try {
      const res = await clientApi.invoiceDetail(invoiceId);
      if (routeDetailId.value !== invoiceId) return;
      currentRow.value = res.data || null;
      detailVisible.value = Boolean(currentRow.value);
    } catch (error: unknown) {
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.invoiceDetailLoadFailed')));
    }
  }

  function openDetail(row: InvoiceRecord) {
    currentRow.value = row;
    detailVisible.value = true;
    const invoiceId = normalizeInvoiceId(row?.id);
    if (invoiceId) {
      void router.replace({
        path: '/client/invoices',
        query: { ...route.query, detail: String(invoiceId) },
      });
    }
  }

  function closeDetail() {
    detailVisible.value = false;
    currentRow.value = null;
    routeDetailId.value = 0;
    if (route.query.detail !== undefined) {
      const nextQuery = { ...route.query };
      delete nextQuery.detail;
      void router.replace({ path: '/client/invoices', query: nextQuery });
    }
  }

  function goToPay(row: InvoiceRecord) {
    const invoiceId = normalizeInvoiceId(row?.id);
    if (!invoiceId) {
      MessagePlugin.warning(t('finance.invoice.missingId'));
      return;
    }

    detailVisible.value = false;
    router.push(`/client/invoices/${invoiceId}/pay`);
  }

  function cancelInvoice(row: InvoiceRecord) {
    const dialog = DialogPlugin.confirm({
      header: t('finance.messages.cancelInvoiceTitle'),
      body: t('finance.messages.cancelInvoiceTip'),
      confirmBtn: t('finance.invoice.confirmCancel'),
      cancelBtn: t('finance.invoice.notNow'),
      theme: 'warning',
      async onConfirm() {
        dialog.setConfirmLoading(true);
        canceling.value = true;
        try {
          await clientApi.cancelInvoice(row.id);
          MessagePlugin.success(t('finance.invoice.cancelled'));
          closeDetail();
          await loadData();
          dialog.hide();
        } catch (error: unknown) {
          MessagePlugin.error(getErrorMessage(error, t('finance.messages.cancelInvoiceFailed')));
        } finally {
          canceling.value = false;
          dialog.setConfirmLoading(false);
        }
      },
    });
  }

  onMounted(() => {
    void loadData();
  });

  watch(
    () => route.query.detail,
    (value) => {
      const invoiceId = normalizeInvoiceId(value);
      if (invoiceId) {
        void openDetailById(invoiceId);
        return;
      }

      if (routeDetailId.value) {
        detailVisible.value = false;
        currentRow.value = null;
        routeDetailId.value = 0;
      }
    },
    { immediate: true },
  );

  return {
    router,
    loading,
    summaryLoading,
    canceling,
    list,
    listError,
    total,
    summary,
    filters,
    detailVisible,
    currentRow,
    showTypeSelector,
    loadList,
    loadData,
    loadSummary,
    handleSearch,
    handlePageSizeChange,
    applyQuickFilter,
    openDetail,
    closeDetail,
    goToPay,
    cancelInvoice,
  };
}

export function useInvoiceDetail() {
  const route = useRoute();
  const router = useRouter();
  const userStore = useUserStore();

  const loading = ref(false);
  const canceling = ref(false);
  const paying = ref(false);
  const polling = ref(false);
  const detail = shallowRef<InvoiceRecord | null>(null);
  const selectedPayMethod = ref<PayMethodKey>('');
  const allowBalanceDeduction = ref(false);
  const alipayDialogVisible = ref(false);
  const alipayQrCode = ref('');
  const alipayPaymentNo = ref('');
  const alipayPollToken = ref('');
  const alipayGateway = ref('');
  const appliedDeductionAmount = ref('0.00');
  const alipayAmount = ref('0.00');
  const pollTimer = ref<number | null>(null);

  const invoiceId = computed(() => Number(route.params.id || 0));
  const payMethods = computed<InvoicePaymentMethod[]>(() =>
    Array.isArray(detail.value?.pay_methods) ? detail.value?.pay_methods : [],
  );
  const hasPayMethods = computed(() => payMethods.value.length > 0);
  const selectedPayMethodRecord = computed(
    () => payMethods.value.find((item) => payMethodOptionKey(item) === selectedPayMethod.value) || null,
  );
  const selectedGatewayKey = computed(() => normalizeText(selectedPayMethodRecord.value?.key));
  const selectedPaymentType = computed(() => normalizeText(selectedPayMethodRecord.value?.payment_type));
  const selectedPayMethodName = computed(
    () =>
      normalizeText(selectedPayMethodRecord.value?.name) ||
      normalizeText(selectedPayMethodRecord.value?.label) ||
      t('finance.messages.pay'),
  );
  const paySecurity = computed<InvoicePaymentSecurity>(() => detail.value?.payment_security || {});
  const canPay = computed(() => Boolean(paySecurity.value.can_pay) && isPayableInvoice(detail.value));
  const selectedIsAlipay = computed(
    () => selectedGatewayKey.value === 'alipay' || selectedPaymentType.value === 'alipay',
  );
  const alipayPollingReady = computed(() => Boolean(alipayPaymentNo.value && alipayPollToken.value));
  const balanceAmount = computed(() => normalizeMoney(userStore.info?.cash_balance || 0));
  const payableAmount = computed(() => normalizeMoney(detail.value?.payable_amount || 0));
  const canDeductBalance = computed(() => balanceAmount.value > 0 && payableAmount.value > 0);
  const autoDeductionAmount = computed(() => normalizeMoney(Math.min(balanceAmount.value, payableAmount.value)));
  const estimatedAlipayAmount = computed(() =>
    normalizeMoney(Math.max(payableAmount.value - autoDeductionAmount.value, 0)),
  );
  const balanceText = computed(() => `¥${formatMoney(balanceAmount.value)}`);
  const autoDeductionAmountText = computed(() => formatMoney(autoDeductionAmount.value));
  const estimatedAlipayAmountText = computed(() => formatMoney(estimatedAlipayAmount.value));
  const appliedDeductionAmountText = computed(() => formatMoney(appliedDeductionAmount.value));
  const hasAppliedBalanceDeduction = computed(() => Number(appliedDeductionAmount.value || 0) > 0);
  const alipayPayableAmount = computed(() => alipayAmount.value || formatMoney(payableAmount.value));
  const showBalanceDeductionOption = computed(() => selectedIsAlipay.value && canDeductBalance.value);
  const showPayActions = computed(() => Boolean(detail.value && isPayableInvoice(detail.value)));
  const payTip = computed(() => {
    if (!canPay.value) return t('finance.messages.cannotPay');
    if (selectedIsAlipay.value && allowBalanceDeduction.value) {
      return t('finance.messages.balanceDeductionHint', {
        balance: autoDeductionAmountText.value,
        alipay: estimatedAlipayAmountText.value,
      });
    }
    if (selectedGatewayKey.value && !['balance', 'free'].includes(selectedGatewayKey.value)) {
      return t('finance.messages.qrGeneratedHint', { method: selectedPayMethodName.value });
    }
    if (selectedPayMethod.value === 'balance') return t('finance.messages.balancePayHint');
    return t('finance.messages.zeroAmountHint');
  });

  function clearPollingTimer() {
    if (pollTimer.value !== null) {
      window.clearInterval(pollTimer.value);
      pollTimer.value = null;
    }
  }

  function resetPaymentPayload() {
    alipayDialogVisible.value = false;
    alipayQrCode.value = '';
    alipayPaymentNo.value = '';
    alipayPollToken.value = '';
    alipayGateway.value = '';
    appliedDeductionAmount.value = '0.00';
    alipayAmount.value = formatMoney(payableAmount.value);
    clearPollingTimer();
  }

  function syncPayMethod() {
    if (!payMethods.value.length) {
      selectedPayMethod.value = '';
      return;
    }

    if (payMethods.value.some((item) => payMethodOptionKey(item) === selectedPayMethod.value)) return;
    selectedPayMethod.value = coercePayMethodKey(payMethodOptionKey(payMethods.value[0]));
  }

  function selectPayMethod(value: unknown) {
    selectedPayMethod.value = coercePayMethodKey(value);
    allowBalanceDeduction.value = false;
    resetPaymentPayload();
  }

  function handleDeductionToggle() {
    resetPaymentPayload();
  }

  async function refreshClientInfo() {
    try {
      await userStore.getUserInfo();
    } catch {
      // 余额信息可在下次进入页面时刷新，不影响当前支付状态展示。
    }
  }

  function applyAlipayPayload(payload: InvoiceAlipayPaymentPayload | null | undefined, usedBalanceDeduction: boolean) {
    const data = payload || {};
    alipayQrCode.value = String(data.qr_code || '');
    alipayPaymentNo.value = String(data.payment_no || '');
    alipayPollToken.value = String(data.poll_token || '');
    alipayGateway.value = String(data.gateway || data.gateway_key || selectedGatewayKey.value || '');
    appliedDeductionAmount.value = usedBalanceDeduction
      ? String(data.balance_amount || autoDeductionAmountText.value)
      : '0.00';
    alipayAmount.value = String(
      data.amount || estimatedAlipayAmountText.value || detail.value?.payable_amount || '0.00',
    );
    alipayDialogVisible.value = Boolean(alipayQrCode.value);
  }

  // 详情并发守卫：快速切换发票/订单/支付详情时，旧请求晚返回不得覆盖当前路由的最新态。
  let detailRequestSeq = 0;
  // 支付成功后准备自动去实例页期间，loadDetail 不得再抢先 replace 回账单列表。
  let postPaymentRedirectActive = false;
  let postPaymentRedirectToken = 0;

  async function loadDetail() {
    if (!invoiceId.value) return;
    const seq = ++detailRequestSeq;
    loading.value = true;
    try {
      const res = await clientApi.invoiceDetail(invoiceId.value);
      if (seq !== detailRequestSeq) {
        return;
      }
      detail.value = res.data || null;
      alipayAmount.value = formatMoney(payableAmount.value);
      syncPayMethod();
      if (detail.value && !isPayableInvoice(detail.value)) {
        resetPaymentPayload();
        if (postPaymentRedirectActive) return;
        await router.replace({
          path: '/client/invoices',
          query: { detail: String(invoiceId.value) },
        });
        return;
      }
      if (detail.value?.status === 1) {
        resetPaymentPayload();
      }
    } catch (error: unknown) {
      if (seq !== detailRequestSeq) {
        return;
      }
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.invoiceDetailLoadFailed')));
    } finally {
      if (seq === detailRequestSeq) {
        loading.value = false;
      }
    }
  }

  function handleCancel() {
    if (!invoiceId.value) return;
    const dialog = DialogPlugin.confirm({
      header: t('finance.messages.cancelInvoiceTitle'),
      body: t('finance.messages.cancelInvoiceConfirmTip'),
      confirmBtn: t('finance.invoice.confirmCancel'),
      cancelBtn: t('finance.invoice.notNow'),
      theme: 'warning',
      async onConfirm() {
        dialog.setConfirmLoading(true);
        canceling.value = true;
        try {
          await clientApi.cancelInvoice(invoiceId.value);
          MessagePlugin.success(t('finance.invoice.cancelled'));
          resetPaymentPayload();
          await loadDetail();
          dialog.hide();
        } catch (error: unknown) {
          MessagePlugin.error(getErrorMessage(error, t('finance.messages.cancelInvoiceFailed')));
        } finally {
          canceling.value = false;
          dialog.setConfirmLoading(false);
        }
      },
    });
  }

  async function waitForProvisionedService(token: number, orderId: number) {
    for (const delay of SERVICE_PROVISIONING_RETRY_DELAYS) {
      await waitForRetry(delay);
      if (token !== postPaymentRedirectToken) return 0;
      try {
        const res = await clientApi.invoiceDetail(invoiceId.value, { silentError: true });
        if (token !== postPaymentRedirectToken) return 0;
        const serviceId = resolveLinkedServiceId(res.data);
        if (serviceId > 0) return serviceId;
      } catch {
        // 开通轮询偶发失败不打断退避，超时由外层提示并回到实例列表。
      }
      if (orderId > 0) {
        // 订单详情暂时读不到时继续下一轮；新购实例以账单或订单任一处先出现的 ID 为准。
        const serviceId = await fetchOrderServiceId(token, orderId);
        if (token !== postPaymentRedirectToken) return 0;
        if (serviceId > 0) return serviceId;
      }
      if (token !== postPaymentRedirectToken) return 0;
    }
    return 0;
  }

  /** 本地实例创建后会先写 order.service_id / service_snapshot，账单详情未必暴露它。 */
  async function fetchOrderServiceId(token: number, orderId: number) {
    if (orderId <= 0) return 0;
    try {
      const res = await clientApi.orderDetail(orderId, { silentError: true });
      if (token !== postPaymentRedirectToken) return 0;
      return resolveLinkedServiceId(res.data);
    } catch {
      return 0;
    }
  }

  /**
   * 支付成功后的自动去向：
   * - 新购账单：进入刚开通的实例控制台；异步开通时退避轮询账单详情与订单，超时回实例列表并提示。
   * - 续费/升级账单：仅在已知关联实例时回到该实例。
   * - 充值/退款/手工等非商品账单不进入实例页，维持原有账单流转。
   * 返回 true 表示已接管后续跳转，调用方不再调用 loadDetail 抢占路由。
   */
  function startPostPaymentRedirect(rawInvoice: unknown, previousDetail: InvoiceRecord | null | undefined) {
    const kind =
      resolveInvoiceKind(rawInvoice) || resolveInvoiceKind(previousDetail) || resolveInvoiceKind(detail.value);
    const initialServiceId =
      resolveLinkedServiceId(rawInvoice) ||
      resolveLinkedServiceId(previousDetail) ||
      resolveLinkedServiceId(detail.value);
    const orderId =
      resolveInvoiceOrderId(rawInvoice) || resolveInvoiceOrderId(previousDetail) || resolveInvoiceOrderId(detail.value);
    const isNewPurchase = kind === 'new';
    const shouldReturnToExistingService = (kind === 'renew' || kind === 'upgrade') && initialServiceId > 0;

    if (!isNewPurchase && !shouldReturnToExistingService) return false;

    const token = ++postPaymentRedirectToken;
    postPaymentRedirectActive = true;

    void (async () => {
      try {
        let serviceId = initialServiceId;
        if (serviceId <= 0) {
          await loadDetail();
          if (token !== postPaymentRedirectToken) return;
          serviceId = resolveLinkedServiceId(detail.value);
        }
        if (serviceId <= 0 && orderId > 0) {
          serviceId = await fetchOrderServiceId(token, orderId);
          if (token !== postPaymentRedirectToken) return;
        }
        if (serviceId <= 0 && isNewPurchase) {
          serviceId = await waitForProvisionedService(token, orderId);
        }
        if (token !== postPaymentRedirectToken) return;

        if (serviceId > 0) {
          await router.replace(`/client/services/${serviceId}`);
          return;
        }

        if (isNewPurchase) {
          MessagePlugin.warning(t('finance.messages.serviceProvisioningRedirect'));
          await router.replace('/client/services');
          return;
        }

        // 续费/升级暂时拿不到关联实例时保持原有出口，避免跳到错误实例。
        postPaymentRedirectActive = false;
        await router.replace({
          path: '/client/invoices',
          query: { detail: String(invoiceId.value) },
        });
      } catch {
        if (token !== postPaymentRedirectToken) return;
        postPaymentRedirectActive = false;
        if (isNewPurchase) {
          MessagePlugin.warning(t('finance.messages.serviceProvisioningRedirect'));
          try {
            await router.replace('/client/services');
          } catch {
            // 导航被拦截时保持当前已支付页，不再抛出未处理异常。
          }
        }
      } finally {
        if (token === postPaymentRedirectToken) {
          postPaymentRedirectActive = false;
        }
      }
    })();

    return true;
  }

  async function executeBalancePayment() {
    const sessionToken = String(paySecurity.value.session_token || '');
    if (!invoiceId.value || !sessionToken) {
      MessagePlugin.warning(t('finance.invoice.sessionExpired'));
      return;
    }

    paying.value = true;
    try {
      const res = await clientApi.payInvoiceByBalance(invoiceId.value, {
        payment_session_token: sessionToken,
      });
      MessagePlugin.success(t('finance.invoice.paid'));
      resetPaymentPayload();
      await refreshClientInfo();
      const previousDetail = detail.value;
      detail.value = res.data?.invoice || detail.value;
      if (!startPostPaymentRedirect(res.data?.invoice, previousDetail)) {
        await loadDetail();
      }
    } catch (error: unknown) {
      // 支付会被账户策略拦截（40301 + scope=account_policy）：拦截器已弹补齐对话框时不再重复 toast
      reportRequestError(error, t('finance.messages.balancePayFailed'));
    } finally {
      paying.value = false;
    }
  }

  /**
   * 零元账单（免费领取 / 试用价 0 等）：没有余额或网关可扣，直接走 0 元收口。
   * 后端 payInvoiceByBalance 对金额 <= 0 的账单走 settleZeroAmountInvoice：
   * 不建支付单、不动余额，只推进状态并触发履约。
   */
  async function handleSettleZeroAmount() {
    const sessionToken = String(paySecurity.value.session_token || '');
    if (!invoiceId.value || !sessionToken) {
      MessagePlugin.warning(t('finance.invoice.sessionExpired'));
      return;
    }

    paying.value = true;
    try {
      const res = await clientApi.payInvoiceByBalance(invoiceId.value, {
        payment_session_token: sessionToken,
      });
      MessagePlugin.success(t('finance.invoice.paid'));
      resetPaymentPayload();
      await refreshClientInfo();
      const previousDetail = detail.value;
      detail.value = res.data?.invoice || detail.value;
      if (!startPostPaymentRedirect(res.data?.invoice, previousDetail)) {
        await loadDetail();
      }
    } catch (error) {
      reportRequestError(error, t('finance.messages.balancePayFailed'));
    } finally {
      paying.value = false;
    }
  }

  function handlePayByBalance() {
    const dialog = DialogPlugin.confirm({
      header: t('finance.messages.balancePayTitle'),
      body: t('finance.messages.balancePayConfirm', { amount: formatMoney(payableAmount.value) }),
      confirmBtn: t('finance.invoice.confirmPay'),
      cancelBtn: t('common.cancel'),
      theme: 'warning',
      async onConfirm() {
        dialog.setConfirmLoading(true);
        try {
          await executeBalancePayment();
          if (Number(detail.value?.status) === 1) dialog.hide();
        } finally {
          dialog.setConfirmLoading(false);
        }
      },
    });
  }

  async function handlePayByAlipay() {
    const sessionToken = String(paySecurity.value.session_token || '');
    if (!invoiceId.value || !sessionToken) {
      MessagePlugin.warning(t('finance.invoice.sessionExpired'));
      return;
    }

    const gateway = selectedGatewayKey.value;
    if (!gateway || ['balance', 'free'].includes(gateway)) {
      MessagePlugin.warning(t('finance.invoice.selectPaymentMethod'));
      return;
    }

    if (selectedIsAlipay.value && allowBalanceDeduction.value && balanceAmount.value >= payableAmount.value) {
      handlePayByBalance();
      return;
    }

    const gatewayPayload: Record<string, unknown> = {
      payment_session_token: sessionToken,
      gateway,
    };
    if (selectedPaymentType.value) {
      gatewayPayload.payment_type = selectedPaymentType.value;
    }

    const shouldUseBalanceDeduction = selectedIsAlipay.value && allowBalanceDeduction.value && canDeductBalance.value;
    paying.value = true;
    try {
      const res = shouldUseBalanceDeduction
        ? await clientApi.payInvoiceByBalanceAndAlipay(invoiceId.value, {
            payment_session_token: sessionToken,
            balance_amount: autoDeductionAmount.value,
          })
        : await clientApi.payInvoiceByAlipay(invoiceId.value, gatewayPayload);
      const payload = res.data;
      applyAlipayPayload(payload, shouldUseBalanceDeduction);

      if (alipayQrCode.value) {
        MessagePlugin.success(t('finance.messages.qrGenerated', { method: selectedPayMethodName.value }));
        clearPollingTimer();
        pollTimer.value = window.setInterval(() => {
          if (!polling.value && alipayPollingReady.value) {
            void pollAlipayStatus(true);
          }
        }, 5000);
      }
    } catch (error: unknown) {
      // 同上：账户策略拦截时由拦截器的对话框负责反馈
      reportRequestError(error, t('finance.messages.qrGenerateFailed', { method: selectedPayMethodName.value }));
    } finally {
      paying.value = false;
    }
  }

  async function pollAlipayStatus(silent = false) {
    if (!invoiceId.value || !alipayPollingReady.value) return;

    polling.value = true;
    try {
      const res = await clientApi.queryInvoiceAlipayStatus(invoiceId.value, {
        payment_no: alipayPaymentNo.value,
        poll_token: alipayPollToken.value,
        ...(alipayGateway.value ? { gateway: alipayGateway.value } : {}),
      });
      const payload = res.data || {};
      if (payload.paid) {
        clearPollingTimer();
        resetPaymentPayload();
        MessagePlugin.success(t('finance.invoice.paid'));
        await refreshClientInfo();
        const previousDetail = detail.value;
        detail.value = payload.invoice || detail.value;
        if (!startPostPaymentRedirect(payload.invoice, previousDetail)) {
          await loadDetail();
        }
      } else if (!silent) {
        MessagePlugin.info(payload.message || t('finance.messages.notPaidYet'));
      }
    } catch (error: unknown) {
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.queryPaymentStatusFailed')));
    } finally {
      polling.value = false;
    }
  }

  watch(
    () => detail.value?.status,
    (status) => {
      if (Number(status) === 1) {
        clearPollingTimer();
        resetPaymentPayload();
      }
    },
  );

  watch(
    () => [detail.value?.payable_amount, userStore.info?.cash_balance],
    () => {
      if (!showBalanceDeductionOption.value) {
        allowBalanceDeduction.value = false;
      }

      if (!alipayQrCode.value) {
        alipayAmount.value = formatMoney(payableAmount.value);
      }
    },
  );

  watch(
    invoiceId,
    (id) => {
      postPaymentRedirectToken += 1;
      postPaymentRedirectActive = false;
      detail.value = null;
      selectedPayMethod.value = '';
      allowBalanceDeduction.value = false;
      resetPaymentPayload();
      if (id > 0) void loadDetail();
    },
    { immediate: true },
  );

  onBeforeUnmount(() => {
    postPaymentRedirectToken += 1;
    postPaymentRedirectActive = false;
    clearPollingTimer();
  });

  return {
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
    invoiceId,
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
  };
}
