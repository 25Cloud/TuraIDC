<template>
  <section class="client-recharge">
    <header class="client-page-heading">
      <h1>{{ $t('client.dashboard.quickTopUp') }}</h1>
    </header>

    <div class="recharge-panel">
      <header class="recharge-balance">
        <div>
          <h2>{{ $t('recharge.currentBalance') }}</h2>
          <span class="balance-value">{{ balance }}</span> {{ $t('client.dashboard.currencyUnit') }}
        </div>
        <a-button @click="$router.push('/client/payments')">{{ $t('client.dashboard.quickPaymentRecords') }}</a-button>
      </header>

      <form class="recharge-form" @submit.prevent="submit">
        <label class="field-label" for="recharge-amount">{{ $t('recharge.amountLabel') }}</label>
        <div>
          <a-input
            v-model="inputAmount"
            class="amount-input"
            :input-attrs="{ id: 'recharge-amount', inputmode: 'decimal', 'aria-describedby': 'amount-hint' }"
            :error="amount === null"
            :disabled="submitting"
          >
            <template #suffix>{{ $t('client.dashboard.currencyUnit') }}</template>
          </a-input>
          <p id="amount-hint" :class="{ 'is-invalid': amount === null }">{{ $t('recharge.amountHint') }}</p>
          <div class="choices presets">
            <button
              v-for="item in RECHARGE_PRESET_AMOUNTS"
              :key="item"
              type="button"
              :disabled="submitting"
              :aria-pressed="amount === item"
              @click="inputAmount = String(item)"
            >
              ¥{{ item }}
            </button>
          </div>
        </div>

        <span id="recharge-method" class="field-label">{{ $t('recharge.method') }}</span>
        <div class="choices" role="group" aria-labelledby="recharge-method">
          <span v-if="paymentGatewaysLoading" role="status">{{ $t('recharge.paymentGatewaysLoading') }}</span>
          <template v-else-if="paymentGateways.length">
            <button
              v-for="option in paymentGateways"
              :key="paymentOptionKey(option)"
              type="button"
              class="pay-method"
              :disabled="submitting"
              :aria-pressed="selectedGateway === paymentOptionKey(option)"
              :title="option.label || option.name"
              @click="selectedGateway = paymentOptionKey(option)"
            >
              <img
                v-if="paymentMethodIconUrl(option)"
                class="pay-method-icon-image"
                :src="paymentMethodIconUrl(option)"
                :alt="option.name || option.label || ''"
              />
              <component
                :is="paymentMethodIcon(option)"
                v-else
                :class="payMethodToneClass(option)"
                aria-hidden="true"
              />
              <span class="pay-method-text">
                <strong>{{ option.name || option.label }}</strong>
                <!-- 第二行放目录里的说明（label），与名称重复时回退到通用提示 -->
                <small>{{
                  option.label && option.label !== option.name ? option.label : $t('recharge.scanToPay')
                }}</small>
              </span>
            </button>
          </template>
          <template v-else>
            <span role="alert">{{ $t('recharge.noPaymentGatewayHint') }}</span>
            <a-button @click="loadPaymentGateways">{{ $t('serviceConsole.panelState.retry') }}</a-button>
          </template>
        </div>

        <span class="field-label">{{ $t('recharge.actualAmount') }}</span>
        <span class="amount-payable">{{
          amount === null ? '—' : `${amountText} ${$t('client.dashboard.currencyUnit')}`
        }}</span>

        <template v-if="!payment">
          <div class="agreement">
            <a-checkbox v-model="agreed" :disabled="submitting">{{ $t('recharge.agreed') }}</a-checkbox>
            <router-link to="/client/help">{{ $t('recharge.help') }}</router-link>
          </div>
          <div class="submit-row">
            <a-button type="primary" html-type="submit" :loading="submitting" :disabled="!canSubmit">
              {{ $t('recharge.rechargeNow') }}
            </a-button>
          </div>
        </template>

        <section v-else ref="result" class="payment-result" tabindex="-1" aria-live="polite">
          <strong v-if="paid" class="success"><icon-check-circle /> {{ $t('recharge.paySuccess') }}</strong>
          <strong v-else-if="ended">{{ ended }}</strong>
          <template v-else>
            <strong>{{ $t('finance.messages.scanToPay', { method: method?.name }) }}</strong>
            <qrcode-vue class="payment-qr" :value="payment.qr_code" :size="160" level="H" render-as="svg" />
            <p v-if="pollError" role="alert" class="is-invalid">{{ pollError }}</p>
            <p v-else>{{ $t('finance.messages.pollingTip') }}</p>
            <p v-if="mobile && method && channel(method) === 'wxpay'">{{ $t('recharge.wechatPayTip') }}</p>
            <p v-if="mobile && method && channel(method) === 'alipay'">{{ $t('recharge.alipayPayTip') }}</p>
          </template>
          <p>
            {{ $t('recharge.merchantOrderNo') }} <span>{{ payment.payment_no }}</span>
          </p>
          <div class="result-actions">
            <template v-if="!paid && !ended">
              <a-button type="primary" :loading="polling" @click="pollRechargeStatus(true)">
                {{ $t('invoiceDetail.refreshStatus') }}
              </a-button>
              <a-button v-if="mobile" @click="copyPayUrl">{{ $t('recharge.copyLink') }}</a-button>
            </template>
            <a-button v-if="paid || ended || pollError" @click="clearPayment">{{
              $t('recharge.continueRecharge')
            }}</a-button>
          </div>
        </section>
      </form>
    </div>

    <a-modal
      v-model:visible="confirming"
      role="dialog"
      aria-modal="true"
      :aria-label="$t('recharge.confirmTitle')"
      :title="$t('recharge.confirmTitle')"
      :ok-text="$t('finance.invoice.confirmPay')"
      :cancel-text="$t('finance.invoice.notNow')"
      unmount-on-close
      @ok="createOrder(false)"
    >
      {{ $t('recharge.confirmBody', { method: method?.name, amount: amountText }) }}
    </a-modal>
  </section>
</template>
<script setup lang="ts">
import {
  IconAlipayCircle as LogoAlipayFilledIcon,
  IconCheckCircle,
  IconIdcard as CreditcardIcon,
  IconWechatpay as LogoWechatpayFilledIcon,
} from '@arco-design/web-vue/es/icon';
import { computed, defineAsyncComponent, nextTick, onMounted, ref } from 'vue';

import { useMediaQuery } from '@/composables/useMediaQuery';
import { RECHARGE_PRESET_AMOUNTS, useRecharge } from '@/domains/finance/useRecharge';
import type { RechargeGatewayOption } from '@/types/client';
import { formatMoney } from '@/utils/format';

const QrcodeVue = defineAsyncComponent(() => import('qrcode.vue'));
const mobile = useMediaQuery('(width < 48rem)');
const agreed = ref(true);
const confirming = ref(false);
const result = ref<HTMLElement>();
const {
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
} = useRecharge();
const amountText = computed(() => formatMoney(amount.value));
const canSubmit = computed(
  () => agreed.value && amount.value !== null && !!method.value && !submitting.value && !payment.value,
);

function channel(option: RechargeGatewayOption) {
  return option.payment_type || (option.key === 'wechat' ? 'wxpay' : option.key);
}

function paymentOptionKey(method: RechargeGatewayOption) {
  return String(method.option_key || method.key || '').trim();
}

function paymentMethodIcon(method: RechargeGatewayOption) {
  // 后端支付方式目录下发的图标令牌优先，其次才按网关/payment_type 猜
  const token = String(method.icon || '').trim();
  if (token === 'alipay') return LogoAlipayFilledIcon;
  if (token === 'wxpay') return LogoWechatpayFilledIcon;
  if (token === 'unionpay' || token === 'card') return CreditcardIcon;
  if (method.key === 'alipay' || method.payment_type === 'alipay') return LogoAlipayFilledIcon;
  if (method.key === 'wechat' || method.payment_type === 'wxpay') return LogoWechatpayFilledIcon;
  return CreditcardIcon;
}

/** 图标是 http(s) 地址时用 <img> 渲染（只放行 http(s)，后端已按白名单校验） */
function paymentMethodIconUrl(method: RechargeGatewayOption) {
  const icon = String(method.icon || '').trim();
  return /^https?:\/\//i.test(icon) ? icon : '';
}

// 支付宝/微信品牌图标用官方品牌色区分渠道；选中主色按钮内回退继承色
function payMethodToneClass(method: RechargeGatewayOption) {
  const token = String(method.icon || '').trim();
  if (token === 'alipay') return 'pay-channel-tone--alipay';
  if (token === 'wxpay') return 'pay-channel-tone--wechat';
  if (method.key === 'alipay' || method.payment_type === 'alipay') return 'pay-channel-tone--alipay';
  if (method.key === 'wechat' || method.payment_type === 'wxpay') return 'pay-channel-tone--wechat';
  return '';
}

function submit() {
  if (!canSubmit.value || confirming.value) return;
  if (mobile.value) void createOrder(true);
  else confirming.value = true;
}

async function createOrder(launchApp: boolean) {
  if (!canSubmit.value) return;
  await handleCreateOrder(launchApp);
  await nextTick();
  result.value?.focus();
}

onMounted(loadPaymentGateways);
</script>
<style scoped lang="less">
.client-recharge {
  color: var(--color-text-1);
  font: var(--fs-body-size) / var(--fs-body-line) var(--fs-font-family);
  overflow-wrap: anywhere;
}

.recharge-panel {
  margin-top: var(--fs-content-inset);
  padding: min(15px, var(--fs-content-inset));
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);
  container-type: inline-size;
}

.recharge-balance {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: 8px;
  padding-bottom: 16px;
  border-bottom: 1px solid var(--color-border-2);

  h2 {
    margin: 0 0 4px;
    font-size: 16px;
    font-weight: 600;
    line-height: 22px;
  }
  .balance-value {
    font-size: 24px;
    line-height: 36px;
    font-variant-numeric: tabular-nums;
  }
}

.recharge-form {
  display: grid;
  grid-template-columns: max-content minmax(0, 1fr);
  gap: 16px 20px;
  padding: 20px 0 12px;

  p {
    margin: 0;
    color: var(--color-text-2);
  }
  .is-invalid {
    color: rgb(var(--danger-6));
  }
}

.field-label,
.amount-payable,
.choices,
.agreement,
.result-actions {
  display: flex;
  align-items: center;
  min-height: var(--fs-control-height);
  flex-wrap: wrap;
  gap: 8px;
}

.field-label {
  color: var(--color-text-2);
  align-self: start;
}
.amount-input {
  width: min(260px, 100%);
}
#amount-hint {
  margin: 4px 0 8px;
}
.amount-payable {
  font-size: 16px;
  font-variant-numeric: tabular-nums;
}
.agreement,
.submit-row,
.payment-result {
  grid-column: 2;
}
.agreement {
  a {
    color: rgb(var(--primary-6));
    text-decoration: none;
  }
  a:hover {
    text-decoration: underline;
  }
  :deep(.arco-checkbox) {
    margin: 0;
    padding: 0;
    min-height: var(--fs-control-height);
  }
}

.choices button[aria-pressed] {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  gap: 6px;
  padding: 4px 8px;
  width: 64px;
  min-height: var(--fs-control-height);
  border: 1px solid var(--color-border-3);
  background: var(--color-bg-2);
  color: var(--color-text-1);
  font: inherit;
  cursor: pointer;
  transition:
    border-color 0.3s,
    color 0.3s;

  &:hover,
  &[aria-pressed='true'] {
    border-color: rgb(var(--primary-6));
    color: rgb(var(--primary-6));
  }
  &:focus-visible {
    outline: 2px solid rgb(var(--primary-6));
    outline-offset: 2px;
  }
  &:disabled {
    cursor: wait;
  }
  &.pay-method {
    width: 160px;
  }
  .arco-icon {
    flex: none;
    font-size: 16px;
  }
  .pay-method-icon-image {
    flex: none;
    width: 1.125rem;
    height: 1.125rem;
    object-fit: contain;
  }
  .pay-method-text {
    display: inline-flex;
    flex-direction: column;
    align-items: flex-start;
    min-width: 0;
    line-height: 1.25;

    strong {
      font-weight: 600;
    }
    small {
      font-size: 11px;
      font-weight: 400;
      color: var(--color-text-3);
    }
  }
  .pay-channel-tone--alipay {
    color: #1677ff;
  }
  .pay-channel-tone--wechat {
    color: #07c160;
  }
}

.payment-result {
  display: grid;
  justify-items: start;
  gap: 10px;
  scroll-margin-block: 80px;

  &:focus {
    outline: none;
  }
  .payment-qr {
    box-sizing: content-box;
    background: white;
    padding: 12px;
  }
  .success {
    color: rgb(var(--success-6));
    font-size: 16px;
  }
  span {
    color: var(--color-text-1);
  }
}

@container (width < 560px) {
  .recharge-form {
    grid-template-columns: minmax(0, 1fr);
    row-gap: 8px;
    padding-top: 16px;
  }
  .field-label {
    min-height: 0;
  }
  div + .field-label {
    margin-top: 8px;
  }
  .agreement,
  .submit-row,
  .payment-result {
    grid-column: 1;
  }
  .amount-input,
  .submit-row :deep(.arco-btn) {
    width: 100%;
  }
  .choices button[aria-pressed] {
    flex: 1 1 40px;
    width: auto;
    padding-inline: 2px;
    &.pay-method {
      flex: 1 1 112px;
      width: auto;
      padding-inline: 6px;
    }
  }
}
</style>
