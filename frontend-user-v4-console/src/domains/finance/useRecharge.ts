import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue';
import { useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type {
  RechargeGatewayOption,
  RechargeOrderPayload,
  RechargeStatusPayload,
  ServiceInstance,
} from '@/types/client';
import { getErrorMessage, reportRequestError } from '@/utils/error';
import { copyText, formatMoney } from '@/utils/format';

const ACTIVE_SERVICE_STATUS = 1;
const SEVEN_DAYS_MS = 7 * 24 * 60 * 60 * 1000;

export const RECHARGE_PRESET_AMOUNTS = [20, 50, 100, 200, 500];

export { formatMoney };

export function normalizeRechargeAmount(value: unknown) {
  const amount = Number(value || 0);
  if (!Number.isFinite(amount)) return 20;
  return Math.min(50000, Math.max(1, Math.round(amount * 100) / 100));
}

function parseDateTime(value: unknown) {
  const text = String(value || '').trim();
  if (!text) return null;
  const timestamp = new Date(text.replace(' ', 'T')).getTime();
  return Number.isFinite(timestamp) ? timestamp : null;
}

function isRenewableService(service: ServiceInstance) {
  return Number(service.status) === ACTIVE_SERVICE_STATUS && Number(service.id || 0) > 0;
}

function resolveAlipayLaunchUrl(rawUrl: unknown) {
  const url = String(rawUrl || '').trim();
  if (!url) return '';
  if (/^alipays?:\/\//i.test(url)) return url;
  if (/^https?:\/\//i.test(url)) {
    return `alipays://platformapi/startapp?appId=20000067&url=${encodeURIComponent(url)}`;
  }
  if (/^\/\//.test(url)) {
    return `alipays://platformapi/startapp?appId=20000067&url=${encodeURIComponent(`https:${url}`)}`;
  }
  if (/^qr\.alipay\.com\//i.test(url) || /^mclient\.alipay\.com\//i.test(url)) {
    return `alipays://platformapi/startapp?appId=20000067&url=${encodeURIComponent(`https://${url}`)}`;
  }
  return '';
}

function normalizePaymentGatewayOption(item: RechargeGatewayOption): RechargeGatewayOption | null {
  const key = String(item?.key || '').trim();
  if (!key) return null;

  const paymentType = String(item.payment_type || '').trim();
  const optionKey = String(item.option_key || (paymentType ? `${key}:${paymentType}` : key)).trim();
  const name = String(item.name || item.label || key).trim();
  const label = String(item.label || name).trim();
  // 展示名与图标由后端支付方式目录下发，这里必须透传 icon，否则渠道名去掉后图标也一起丢了
  const icon = String(item.icon || '').trim();

  return {
    key,
    option_key: optionKey || key,
    name: name || key,
    label: label || name || key,
    ...(paymentType ? { payment_type: paymentType } : {}),
    ...(icon ? { icon } : {}),
  };
}

function gatewayOptionKey(item: RechargeGatewayOption) {
  return String(item.option_key || item.key || '').trim();
}

function isAlipayGateway(option: RechargeGatewayOption | null) {
  return option?.key === 'alipay' || option?.payment_type === 'alipay';
}

export function useRecharge() {
  const router = useRouter();
  const userStore = useUserStore();

  const amount = ref(10);
  const inputAmount = ref(20);
  const submitting = ref(false);
  const polling = ref(false);
  const rechargePaid = ref(false);
  const summaryLoading = ref(false);
  const paymentGatewaysLoading = ref(true);
  const selectedGateway = ref('');
  const paymentGateways = ref<RechargeGatewayOption[]>([]);
  const paymentPayload = shallowRef<RechargeOrderPayload | (RechargeOrderPayload & RechargeStatusPayload) | null>(null);
  const rechargeSummary = reactive({
    cashBalance: '0.00',
    renewNeeded7Days: '0.00',
  });

  let pollingTimer: number | null = null;

  // 并发守卫：支付单槽位会被「生成订单 / 轮询状态」重复写入，而改金额、换支付方式
  // 又会清空它。不失效在途请求的话，清空之后晚返回的「已支付」轮询会把旧支付单
  // 连同 paid 状态一起复活，用户看着已支付实际没有这单。
  let paymentRequestSeq = 0;

  const activePreset = computed(() => (RECHARGE_PRESET_AMOUNTS.includes(inputAmount.value) ? inputAmount.value : null));
  const amountText = computed(() => formatMoney(inputAmount.value).replace(/\.00$/, ''));
  const qrCodeValue = computed(() => String(paymentPayload.value?.qr_code || ''));
  const paymentNo = computed(() => String(paymentPayload.value?.payment_no || ''));
  const hasPaymentGateways = computed(() => paymentGateways.value.length > 0);
  const selectedPaymentGateway = computed(
    () => paymentGateways.value.find((item) => gatewayOptionKey(item) === selectedGateway.value) || null,
  );
  const selectedPaymentGatewayName = computed(
    () => selectedPaymentGateway.value?.name || selectedPaymentGateway.value?.label || t('finance.messages.pay'),
  );
  const paymentButtonText = computed(() => {
    if (paymentGatewaysLoading.value) return t('finance.messages.paymentMethodLoading');
    if (!hasPaymentGateways.value) return t('finance.messages.noPaymentMethod');
    if (submitting.value) return t('finance.messages.generatingQr');
    if (rechargePaid.value) return t('finance.messages.continueRecharge');
    return paymentPayload.value
      ? t('finance.messages.refreshQr')
      : t('finance.messages.generateQr', { method: selectedPaymentGatewayName.value });
  });
  const qrCodeTitle = computed(() => {
    if (rechargePaid.value) return t('finance.messages.rechargePaid');
    return qrCodeValue.value
      ? t('finance.messages.scanToPay', { method: selectedPaymentGatewayName.value })
      : t('finance.messages.qrPending');
  });
  const qrCodeSubtitle = computed(() => {
    if (rechargePaid.value) return t('finance.messages.afterPaidTip');
    // 有二维码时优先说清楚「扫码后还要在收银台走完一步」：
    // 易支付上游返回的是聚合收银台链接，不是微信/支付宝的最终付款码，
    // 只写「扫码支付」会让用户扫完看不到付款码，以为没生效。
    if (qrCodeValue.value) return t('finance.messages.checkoutAfterScanTip');

    return t('finance.messages.chooseAmountTip');
  });
  const summaryCards = computed(() => [
    {
      key: 'balance',
      label: t('recharge.currentBalance'),
      value: rechargeSummary.cashBalance,
      suffix: '元',
    },
    {
      key: 'renew-needed-7-days',
      label: t('recharge.renewalNeeded'),
      value: rechargeSummary.renewNeeded7Days,
      suffix: '元',
      hint: t('recharge.renewalScanHint'),
      quickFilter: 'expiring_7d',
    },
  ]);

  function selectPreset(value: number) {
    inputAmount.value = value;
  }

  function selectPaymentGateway(optionKey: string) {
    if (!paymentGateways.value.some((item) => gatewayOptionKey(item) === optionKey)) return;
    selectedGateway.value = optionKey;
  }

  function handleAmountChange(value: unknown) {
    const nextAmount = normalizeRechargeAmount(value);
    if (nextAmount !== value) {
      inputAmount.value = nextAmount;
    }
    amount.value = nextAmount;
  }

  function clearPollingTimer() {
    if (pollingTimer !== null) {
      window.clearInterval(pollingTimer);
      pollingTimer = null;
    }
  }

  function clearPaymentPayload() {
    // 先失效在途的订单创建/状态轮询，再清槽位：晚返回的旧结果不得写回
    paymentRequestSeq += 1;
    clearPollingTimer();
    rechargePaid.value = false;
    paymentPayload.value = null;
  }

  function notifyScreenReader(message: string) {
    const region = document.getElementById('aria-live-region');
    if (region) region.textContent = message;
  }

  async function createRechargeOrder(overrideAmount?: number) {
    const targetAmount = normalizeRechargeAmount(overrideAmount ?? amount.value);
    const gateway = selectedPaymentGateway.value;
    if (!gateway) {
      MessagePlugin.warning(t('recharge.noPaymentMethod'));
      return null;
    }

    submitting.value = true;
    rechargePaid.value = false;
    const seq = ++paymentRequestSeq;
    try {
      const payload: Record<string, unknown> = { amount: targetAmount, gateway: gateway.key };
      if (gateway.payment_type) {
        payload.payment_type = gateway.payment_type;
      }

      const response = await clientApi.recharge(payload);
      if (seq !== paymentRequestSeq) return null;
      amount.value = targetAmount;
      inputAmount.value = targetAmount;
      paymentPayload.value = response.data || null;
      MessagePlugin.success(t('recharge.qrCodeGenerated'));
      return paymentPayload.value;
    } catch (error: unknown) {
      if (seq !== paymentRequestSeq) return null;
      // 充值会被账户策略拦截（40301 + scope=account_policy）：拦截器弹了补齐对话框就不再 toast
      reportRequestError(error, t('finance.messages.createRechargeFailed'));
      return null;
    } finally {
      if (seq === paymentRequestSeq) {
        submitting.value = false;
      }
    }
  }

  async function pollRechargeStatus(options: { silentPending?: boolean } = {}) {
    const pollPaymentNo = String(paymentPayload.value?.payment_no || '');
    const pollToken = String(paymentPayload.value?.poll_token || '');
    if (!pollPaymentNo || !pollToken) {
      MessagePlugin.warning(t('recharge.missingPollCredential'));
      return;
    }

    polling.value = true;
    const seq = ++paymentRequestSeq;
    try {
      const response = await clientApi.rechargeStatus(pollPaymentNo, { poll_token: pollToken });
      if (seq !== paymentRequestSeq) return;
      const payload = response.data || {};
      if (payload.paid) {
        rechargePaid.value = true;
        paymentPayload.value = {
          ...paymentPayload.value,
          ...payload,
          paid: true,
        };
        clearPollingTimer();
        await refreshClientInfo();
        rechargeSummary.cashBalance = formatMoney(
          payload.cash_balance ?? userStore.info?.cash_balance ?? rechargeSummary.cashBalance,
        );
        notifyScreenReader(t('finance.messages.payArrived'));
        MessagePlugin.success(t('recharge.successBalanceRefreshed'));
      } else if (!options.silentPending) {
        notifyScreenReader(t('finance.messages.stillProcessing'));
        MessagePlugin.info(payload.message || t('finance.messages.notPaidYet'));
      }
    } catch (error: unknown) {
      if (seq !== paymentRequestSeq) return;
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.queryRechargeStatusFailed')));
    } finally {
      if (seq === paymentRequestSeq) {
        polling.value = false;
      }
    }
  }

  function startAutoPolling(interval = 2000) {
    clearPollingTimer();
    if (!paymentPayload.value?.payment_no || !paymentPayload.value?.poll_token) return;

    void pollRechargeStatus({ silentPending: true });
    pollingTimer = window.setInterval(() => {
      if (!paymentPayload.value?.payment_no || polling.value) return;
      void pollRechargeStatus({ silentPending: true });
    }, interval);
  }

  async function refreshClientInfo() {
    try {
      await userStore.getUserInfo();
    } catch {
      // 余额刷新失败时保留轮询返回的余额，下次进入页面再同步账户资料。
    }
  }

  async function resolvePreviewRenewAmount(service: ServiceInstance) {
    const serviceId = Number(service.id || 0);
    if (serviceId <= 0) return 0;

    try {
      const response = await clientApi.serviceRenewPreview(serviceId);
      const renewPrice = Number(response.data?.renew_price || 0);
      return Number.isFinite(renewPrice) ? renewPrice : 0;
    } catch {
      return 0;
    }
  }

  async function sumRenewAmounts(services: ServiceInstance[], chunkSize = 4) {
    let totalAmount = 0;

    for (let index = 0; index < services.length; index += chunkSize) {
      const currentChunk = services.slice(index, index + chunkSize);
      const amounts = await Promise.all(currentChunk.map((service) => resolvePreviewRenewAmount(service)));
      totalAmount += amounts.reduce((sum, value) => sum + Number(value || 0), 0);
    }

    return totalAmount;
  }

  async function loadRechargeSummary() {
    summaryLoading.value = true;

    try {
      const collectedServices: ServiceInstance[] = [];
      let page = 1;
      let total = 0;
      let pageSize = 50;

      do {
        const response = await clientApi.services({
          page,
          page_size: pageSize,
          status_scope: 'active_pending',
        });

        const payload = response.data || { list: [], total: 0 };
        const list = Array.isArray(payload.list) ? payload.list : [];
        total = Number(payload.total || 0);
        pageSize = Number(payload.page_size || pageSize || 50);
        collectedServices.push(...list);
        page += 1;

        // 终止保护：本页返回空列表或已达最大页数即退出。
        // 后端 total 与实际可返回行数不一致时（过滤、软删、权限裁剪都可能造成），
        // 仅靠 collectedServices.length < total 会永不退出，进充值页即无限刷请求。
        // 写法对齐 frontend-user-v3-www/src/api/site.js 的同类分页循环。
        if (!list.length || page > 100) {
          break;
        }
      } while (collectedServices.length < total);

      const now = Date.now();
      const sevenDaysLater = now + SEVEN_DAYS_MS;
      const renewNeededServices = collectedServices.filter((service) => {
        const expiresAt = parseDateTime(service.expires_at);
        return isRenewableService(service) && expiresAt !== null && expiresAt >= now && expiresAt <= sevenDaysLater;
      });
      const renewNeeded7Days = await sumRenewAmounts(renewNeededServices);

      rechargeSummary.cashBalance = formatMoney(userStore.info?.cash_balance || 0);
      rechargeSummary.renewNeeded7Days = formatMoney(renewNeeded7Days);
    } catch (error: unknown) {
      rechargeSummary.cashBalance = formatMoney(userStore.info?.cash_balance || 0);
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.loadRechargeSummaryFailed')));
    } finally {
      summaryLoading.value = false;
    }
  }

  async function loadPaymentGateways() {
    paymentGatewaysLoading.value = true;

    try {
      const response = await clientApi.rechargeGateways();
      const list = Array.isArray(response.data?.list) ? response.data.list : [];
      paymentGateways.value = list
        .map((item) => normalizePaymentGatewayOption(item))
        .filter((item): item is RechargeGatewayOption => item !== null);

      if (!paymentGateways.value.some((item) => gatewayOptionKey(item) === selectedGateway.value)) {
        selectedGateway.value = paymentGateways.value[0] ? gatewayOptionKey(paymentGateways.value[0]) : '';
      }

      if (!selectedGateway.value) {
        clearPaymentPayload();
      }
    } catch (error: unknown) {
      paymentGateways.value = [];
      selectedGateway.value = '';
      clearPaymentPayload();
      MessagePlugin.error(getErrorMessage(error, t('finance.messages.loadPaymentMethodsFailed')));
    } finally {
      paymentGatewaysLoading.value = false;
    }
  }

  async function handleCreateOrder(isMobileScreen = false) {
    const targetAmount = normalizeRechargeAmount(inputAmount.value);
    inputAmount.value = targetAmount;
    amount.value = targetAmount;

    const result = await createRechargeOrder(targetAmount);
    if (!result?.qr_code) return;

    if (isMobileScreen && isAlipayGateway(selectedPaymentGateway.value)) {
      const launchUrl = resolveAlipayLaunchUrl(result.qr_code);
      if (launchUrl) {
        const iframe = document.createElement('iframe');
        iframe.style.display = 'none';
        iframe.src = launchUrl;
        document.body.appendChild(iframe);
        window.setTimeout(() => {
          if (iframe.parentNode) iframe.parentNode.removeChild(iframe);
        }, 3000);
      }
    }

    startAutoPolling();
  }

  async function copyPayUrl() {
    if (!qrCodeValue.value) return;
    await copyText(qrCodeValue.value, {
      successMsg: t('finance.messages.linkCopied'),
      errorMsg: t('finance.messages.copyUnsupported'),
    });
  }

  function openServiceQuickFilter(quickFilter: unknown) {
    const targetFilter = String(quickFilter || '').trim();
    if (!targetFilter) return;

    router.push({
      path: '/client/services',
      query: { quick_filter: targetFilter },
    });
  }

  watch(
    inputAmount,
    (value) => {
      const nextAmount = normalizeRechargeAmount(value);
      amount.value = nextAmount;
      if (paymentPayload.value && nextAmount !== Number(paymentPayload.value.amount || 0)) {
        clearPaymentPayload();
      }
    },
    { immediate: true },
  );

  watch(selectedGateway, (value, oldValue) => {
    if (oldValue && value !== oldValue) {
      clearPaymentPayload();
    }
  });

  onBeforeUnmount(() => {
    clearPollingTimer();
  });

  return {
    router,
    userStore,
    amount,
    inputAmount,
    activePreset,
    submitting,
    polling,
    rechargePaid,
    summaryLoading,
    paymentGatewaysLoading,
    selectedGateway,
    paymentGateways,
    paymentPayload,
    rechargeSummary,
    amountText,
    qrCodeValue,
    paymentNo,
    paymentButtonText,
    qrCodeTitle,
    qrCodeSubtitle,
    hasPaymentGateways,
    selectedPaymentGateway,
    selectedPaymentGatewayName,
    summaryCards,
    selectPreset,
    selectPaymentGateway,
    handleAmountChange,
    createRechargeOrder,
    pollRechargeStatus,
    startAutoPolling,
    clearPaymentPayload,
    loadRechargeSummary,
    loadPaymentGateways,
    handleCreateOrder,
    copyPayUrl,
    openServiceQuickFilter,
  };
}
