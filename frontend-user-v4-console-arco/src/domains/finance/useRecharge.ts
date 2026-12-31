import { Message } from '@arco-design/web-vue';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';

import clientApi from '@/api/client';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type { RechargeGatewayOption, RechargeOrderPayload } from '@/types/client';
import { getErrorMessage, reportRequestError } from '@/utils/error';
import { copyText, formatMoney } from '@/utils/format';

export const RECHARGE_PRESET_AMOUNTS = [20, 50, 100, 200, 500];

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

function normalizePaymentGatewayOption(item: RechargeGatewayOption) {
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

type PaymentMethod = NonNullable<ReturnType<typeof normalizePaymentGatewayOption>>;

export function useRecharge() {
  const userStore = useUserStore();
  const inputAmount = ref('20');
  const amount = computed(() => {
    const value = inputAmount.value.trim();
    const number = Number(value);
    return /^\d+(?:\.\d{1,2})?$/.test(value) && number >= 1 && number <= 50000 ? number : null;
  });
  const creditedBalance = ref<string | number>();
  const balance = computed(() => formatMoney(creditedBalance.value ?? userStore.info?.cash_balance));
  const paymentGatewaysLoading = ref(true);
  const paymentGateways = ref<PaymentMethod[]>([]);
  const selectedGateway = ref('');
  const method = computed(() => paymentGateways.value.find((item) => item.option_key === selectedGateway.value));
  const payment = shallowRef<RechargeOrderPayload | null>(null);
  const submitting = ref(false);
  const polling = ref(false);
  const paid = ref(false);
  const ended = ref('');
  const pollError = ref('');
  let timer: number | undefined;
  let expiryTimer: number | undefined;
  let paymentRequestSeq = 0;

  async function loadPaymentGateways() {
    paymentGatewaysLoading.value = true;
    try {
      const { data } = await clientApi.rechargeGateways();
      const list = Array.isArray(data?.list) ? data.list : [];
      paymentGateways.value = list.map(normalizePaymentGatewayOption).filter((item): item is PaymentMethod => !!item);
      selectedGateway.value = paymentGateways.value[0]?.option_key ?? '';
    } catch (error: unknown) {
      Message.error(getErrorMessage(error, t('finance.messages.loadPaymentMethodsFailed')));
    } finally {
      paymentGatewaysLoading.value = false;
    }
  }

  function clearPayment() {
    // 切换金额、渠道或离开页面后，旧请求不能更新当前订单或重新启动轮询。
    paymentRequestSeq += 1;
    window.clearTimeout(timer);
    window.clearTimeout(expiryTimer);
    payment.value = null;
    submitting.value = false;
    polling.value = false;
    paid.value = false;
    ended.value = '';
    pollError.value = '';
  }

  async function pollRechargeStatus(manual = false) {
    const order = payment.value;
    if (!order?.payment_no || !order.poll_token || polling.value || paid.value || ended.value) return;
    window.clearTimeout(timer);
    if (order.poll_expires_at && Date.parse(order.poll_expires_at) <= Date.now()) {
      ended.value = t('invoiceDetail.sessionExpired');
      return;
    }

    const seq = paymentRequestSeq;
    polling.value = true;
    pollError.value = '';
    try {
      const { data } = await clientApi.rechargeStatus(order.payment_no, { poll_token: order.poll_token });
      if (seq !== paymentRequestSeq) return;
      if (data?.paid === true) {
        window.clearTimeout(expiryTimer);
        paid.value = true;
        creditedBalance.value = data.balance;
        Message.success(t('finance.messages.payArrived'));
        // 状态接口的余额在账户资料刷新失败时仍然可用。
        void userStore.getUserInfo().catch(() => {});
      } else if (data?.status != null && data.status !== 0) {
        window.clearTimeout(expiryTimer);
        ended.value = data.status_label || t('finance.messages.notPaidYet');
      } else if (data?.message) {
        pollError.value = data.message;
      } else {
        if (manual) Message.info(t('finance.messages.notPaidYet'));
        timer = window.setTimeout((): void => {
          void pollRechargeStatus();
        }, 2000);
      }
    } catch (error: unknown) {
      if (seq === paymentRequestSeq) {
        pollError.value = getErrorMessage(error, t('finance.messages.queryRechargeStatusFailed'));
      }
    } finally {
      if (seq === paymentRequestSeq) polling.value = false;
    }
  }

  async function handleCreateOrder(mobile: boolean) {
    const gateway = method.value;
    if (!gateway || amount.value === null || submitting.value || payment.value) return;
    const seq = ++paymentRequestSeq;
    submitting.value = true;
    try {
      const { data } = await clientApi.recharge({
        amount: amount.value,
        gateway: gateway.key,
        ...(gateway.payment_type ? { payment_type: gateway.payment_type } : {}),
      });
      if (seq !== paymentRequestSeq) return;
      if (!data?.qr_code || !data.payment_no) {
        Message.error(t('finance.messages.createRechargeFailed'));
        return;
      }
      payment.value = data;
      if (!data.poll_token) {
        ended.value = t('recharge.missingPollCredential');
        return;
      }
      // 即使网络错误暂停了轮询，过期时仍要收起二维码。
      const expiresAt = Date.parse(data.poll_expires_at || '');
      if (Number.isFinite(expiresAt)) {
        expiryTimer = window.setTimeout(
          () => {
            window.clearTimeout(timer);
            ended.value = t('invoiceDetail.sessionExpired');
          },
          Math.max(0, expiresAt - Date.now()),
        );
      }
      void pollRechargeStatus();
      if (mobile && !ended.value && (gateway.key === 'alipay' || gateway.payment_type === 'alipay')) {
        const launchUrl = resolveAlipayLaunchUrl(data.qr_code);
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
    } catch (error: unknown) {
      // 账户策略拦截由统一对话框处理，避免重复弹出错误提示。
      if (seq === paymentRequestSeq) reportRequestError(error, t('finance.messages.createRechargeFailed'));
    } finally {
      if (seq === paymentRequestSeq) submitting.value = false;
    }
  }

  async function copyPayUrl() {
    if (!payment.value?.qr_code) return;
    await copyText(payment.value.qr_code, {
      successMsg: t('finance.messages.linkCopied'),
      errorMsg: t('finance.messages.copyUnsupported'),
    });
  }

  watch([amount, selectedGateway], clearPayment, { flush: 'sync' });
  onBeforeUnmount(clearPayment);

  return {
    inputAmount,
    amount,
    balance,
    paymentGatewaysLoading,
    paymentGateways,
    selectedGateway,
    method,
    payment,
    submitting,
    polling,
    paid,
    ended,
    pollError,
    loadPaymentGateways,
    handleCreateOrder,
    pollRechargeStatus,
    clearPayment,
    copyPayUrl,
  };
}
