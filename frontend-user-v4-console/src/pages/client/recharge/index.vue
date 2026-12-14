<template>
  <section class="client-recharge">
    <t-card class="recharge-stage" :bordered="false">
      <div class="recharge-panel">
        <template v-if="isMobileScreen">
          <div class="recharge-mobile">
            <header class="recharge-mobile__hero">
              <h1>{{ $t('recharge.title') }}</h1>
            </header>

            <section class="mobile-balance-card">
              <span class="mobile-balance-card__label">{{ $t('recharge.currentBalance') }}</span>
              <strong class="mobile-balance-card__value">{{ mobileBalanceText }}</strong>
            </section>

            <section class="recharge-mobile__section">
              <label class="field-label recharge-mobile__label">{{ $t('recharge.amountLabel') }}</label>
              <div class="mobile-amount-grid">
                <button
                  v-for="item in RECHARGE_PRESET_AMOUNTS"
                  :key="item"
                  type="button"
                  class="mobile-select-card mobile-select-card--amount"
                  :class="{ 'is-active': !mobileCustomSelected && activePreset === item }"
                  @click="handleMobilePresetSelect(item)"
                >
                  <span class="mobile-select-card__value">¥{{ item }}</span>
                  <check-icon v-if="!mobileCustomSelected && activePreset === item" class="mobile-select-card__mark" />
                </button>
                <button
                  type="button"
                  class="mobile-select-card mobile-select-card--amount"
                  :class="{ 'is-active': mobileCustomSelected }"
                  @click="activateMobileCustomAmount"
                >
                  <span class="mobile-select-card__value">{{ $t('recharge.customAmount') }}</span>
                  <check-icon v-if="mobileCustomSelected" class="mobile-select-card__mark" />
                </button>
              </div>

              <div v-if="mobileCustomSelected" class="field-block recharge-mobile__custom-field">
                <t-input-number
                  v-model="inputAmount"
                  class="amount-input amount-input--mobile"
                  :min="1"
                  :max="50000"
                  :step="1"
                  :decimal-places="2"
                  theme="column"
                  suffix="元"
                  @change="handleAmountChange"
                />
              </div>

              <div class="amount-payable amount-payable--mobile">
                <span>{{ $t('recharge.actualAmount') }}</span>
                <strong>{{ amountText }} 元</strong>
              </div>
            </section>

            <section v-if="hasPaymentGateways" class="recharge-mobile__section">
              <label class="field-label recharge-mobile__label">{{ $t('recharge.method') }}</label>
              <div class="mobile-method-list">
                <button
                  v-for="method in paymentGateways"
                  :key="paymentOptionKey(method)"
                  type="button"
                  class="pay-method-card pay-method-card--mobile"
                  :class="{ 'is-active': selectedGateway === paymentOptionKey(method) }"
                  :aria-pressed="selectedGateway === paymentOptionKey(method)"
                  @click="selectPaymentGateway(paymentOptionKey(method))"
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
                    <strong>{{ method.name || method.label }}</strong>
                    <!-- 第二行放目录里的说明（label），与名称重复时回退到通用提示 -->
                    <small>
                      {{ method.label && method.label !== method.name ? method.label : $t('recharge.scanToPay') }}
                    </small>
                  </span>
                  <span v-if="selectedGateway === paymentOptionKey(method)" class="pay-method-card__check">
                    <check-icon />
                  </span>
                </button>
              </div>
            </section>
            <t-alert
              v-else
              class="recharge-empty-payment"
              theme="warning"
              :message="
                paymentGatewaysLoading ? $t('recharge.paymentGatewaysLoading') : $t('recharge.noPaymentGatewayHint')
              "
            />

            <div class="mobile-agreement">
              <t-checkbox v-model="mobileAgreementChecked">{{ $t('recharge.agreed') }}</t-checkbox>
              <t-button variant="text" theme="primary" size="small" @click="router.push('/client/help')">{{
                $t('recharge.help')
              }}</t-button>
            </div>

            <t-button
              theme="primary"
              size="large"
              block
              class="mobile-submit-button"
              :loading="submitting"
              :disabled="!mobileAgreementChecked || !hasPaymentGateways || paymentGatewaysLoading"
              @click="handleCreateOrder(true)"
            >
              {{ mobileSubmitText }}
            </t-button>

            <div v-if="paymentNo || rechargePaid" class="mobile-payment-meta">
              <div class="meta-row">
                <span>{{ $t('recharge.payStatus') }}</span>
                <strong>{{ rechargePaid ? $t('recharge.paySuccess') : $t('recharge.pendingPay') }}</strong>
              </div>
              <div class="meta-row">
                <span>{{ $t('recharge.merchantOrderNo') }}</span>
                <strong>{{ paymentNo || '--' }}</strong>
              </div>
              <div class="meta-row">
                <span>{{ $t('recharge.payableAmount') }}</span>
                <strong>{{ amountText }} 元</strong>
              </div>
            </div>

            <div v-if="qrCodeValue && !rechargePaid" class="mobile-pay-helper">
              <p>{{ mobilePayHelperText }}</p>
              <t-button size="small" theme="primary" variant="outline" @click="copyPayUrl">{{
                $t('recharge.copyLink')
              }}</t-button>
            </div>
          </div>
        </template>

        <template v-else>
          <div class="panel-main">
            <div class="amount-presets">
              <t-button
                v-for="item in RECHARGE_PRESET_AMOUNTS"
                :key="item"
                :theme="activePreset === item ? 'primary' : 'default'"
                :variant="activePreset === item ? 'base' : 'outline'"
                class="preset-chip"
                @click="selectPreset(item)"
              >
                ¥{{ item }}
              </t-button>
            </div>

            <div class="field-block">
              <label class="field-label">{{ t('recharge.amountQuantity') }}</label>
              <div class="amount-row">
                <t-input-number
                  v-model="inputAmount"
                  class="amount-input"
                  :min="1"
                  :max="50000"
                  :step="1"
                  :decimal-places="2"
                  theme="column"
                  suffix="元"
                  @change="handleAmountChange"
                />
                <div class="amount-payable">
                  <span>{{ t('recharge.actualAmountPrefix') }}</span>
                  <strong>{{ amountText }} 元</strong>
                </div>
              </div>
            </div>

            <div v-if="hasPaymentGateways" class="field-block">
              <label class="field-label">{{ t('recharge.selectPaymentMethod') }}</label>
              <div class="pay-methods">
                <t-button
                  v-for="method in paymentGateways"
                  :key="paymentOptionKey(method)"
                  :theme="selectedGateway === paymentOptionKey(method) ? 'primary' : 'default'"
                  :variant="selectedGateway === paymentOptionKey(method) ? 'base' : 'outline'"
                  :aria-pressed="selectedGateway === paymentOptionKey(method)"
                  class="pay-method"
                  :loading="submitting && selectedGateway === paymentOptionKey(method)"
                  :disabled="submitting || paymentGatewaysLoading"
                  @click="handleGatewayCreate(method)"
                >
                  <template #icon>
                    <img
                      v-if="paymentMethodIconUrl(method)"
                      class="pay-method-icon-image"
                      :src="paymentMethodIconUrl(method)"
                      :alt="method.name || method.label || ''"
                    />
                    <component :is="paymentMethodIcon(method)" v-else :class="payMethodToneClass(method)" />
                  </template>
                  {{
                    selectedGateway === paymentOptionKey(method)
                      ? paymentButtonText
                      : $t('recharge.generateQr', { method: method.name || method.label || $t('recharge.pay') })
                  }}
                </t-button>
              </div>
            </div>
            <t-alert
              v-else
              class="recharge-empty-payment"
              theme="warning"
              :message="
                paymentGatewaysLoading ? $t('recharge.paymentGatewaysLoading') : $t('recharge.noPaymentGatewayHint')
              "
            />
          </div>

          <aside class="qrcode-panel">
            <div class="qrcode-frame" :class="{ 'is-ready': qrCodeValue, 'is-paid': rechargePaid }">
              <img v-if="qrCodeValue && isQrImageValue" class="qrcode-image" :src="qrCodeValue" :alt="qrCodeTitle" />
              <qrcode-vue
                v-else-if="qrCodeValue"
                class="qrcode-svg"
                :class="{ 'is-muted': rechargePaid }"
                :value="qrCodeValue"
                :size="220"
                level="M"
                :margin="2"
                render-as="svg"
              />
              <transition name="payment-success">
                <div v-if="rechargePaid" class="qrcode-success" aria-live="polite">
                  <span class="success-icon">
                    <check-circle-icon />
                  </span>
                  <strong>{{ $t('recharge.paySuccess') }}</strong>
                  <small>{{ $t('recharge.balanceRefreshed') }}</small>
                </div>
              </transition>
              <div v-if="!qrCodeValue" class="qrcode-empty">
                <span class="empty-icon">¥</span>
                <p>{{ $t('recharge.chooseAmountHint') }}</p>
              </div>
            </div>

            <div class="qrcode-meta">
              <p class="qrcode-title">{{ qrCodeTitle }}</p>
              <p v-if="qrCodeSubtitle" class="qrcode-subtitle">{{ qrCodeSubtitle }}</p>
              <div class="meta-row">
                <span>{{ $t('recharge.merchantOrderNo') }}</span>
                <strong>{{ paymentNo || '--' }}</strong>
              </div>
              <div class="meta-row">
                <span>{{ $t('recharge.payableAmount') }}</span>
                <strong>{{ amountText }} 元</strong>
              </div>
            </div>
          </aside>
        </template>
      </div>
    </t-card>
  </section>
</template>
<script setup lang="ts">
import {
  CheckCircleIcon,
  CheckIcon,
  CreditcardIcon,
  LogoAlipayFilledIcon,
  LogoWechatpayFilledIcon,
} from 'tdesign-icons-vue-next';
import { DialogPlugin } from 'tdesign-vue-next';
import { computed, defineAsyncComponent, onMounted, ref } from 'vue';

import { formatMoney, RECHARGE_PRESET_AMOUNTS, useRecharge } from '@/domains/finance/useRecharge';
import { t } from '@/locales';
import type { RechargeGatewayOption } from '@/types/client';

const QrcodeVue = defineAsyncComponent(() => import('qrcode.vue'));

import { useMediaQuery } from '@/composables/useMediaQuery';

const isMobileScreen = useMediaQuery('(width < 48rem)');
const mobileCustomMode = ref(false);
const mobileAgreementChecked = ref(true);

const {
  router,
  userStore,
  inputAmount,
  activePreset,
  submitting,
  rechargePaid,
  paymentGatewaysLoading,
  selectedGateway,
  paymentGateways,
  rechargeSummary,
  amountText,
  qrCodeValue,
  paymentNo,
  paymentButtonText,
  qrCodeTitle,
  qrCodeSubtitle,
  hasPaymentGateways,
  selectedPaymentGateway,
  selectPreset,
  selectPaymentGateway,
  handleAmountChange,
  loadPaymentGateways,
  handleCreateOrder,
  copyPayUrl,
} = useRecharge();

const mobileCustomSelected = computed(() => mobileCustomMode.value || activePreset.value === null);

/**
 * 上游可能把「二维码图片地址」直接塞进 qrcode 字段（data:image/… 或 .png 链接），
 * 那时再拿它去生成二维码，印出来的是一串 base64/URL，用户扫到的就是图片地址而不是付款页。
 * 所以先判断它是不是图片：是图片就直出 <img>，否则才交给 qrcode.vue 编码。
 */
const isQrImageValue = computed(
  () => /^data:image\//i.test(qrCodeValue.value) || /\.(?:png|jpe?g|gif|webp|svg)(?:\?|#|$)/i.test(qrCodeValue.value),
);
const mobileSubmitText = computed(() =>
  rechargePaid.value ? t('recharge.continueRecharge') : t('recharge.rechargeNow'),
);
const mobilePayHelperText = computed(() => {
  if (selectedPaymentGateway.value?.payment_type === 'wxpay') {
    return t('recharge.wechatPayTip');
  }

  return t('recharge.alipayPayTip');
});

const mobileBalanceText = computed(() => {
  if (rechargePaid.value) {
    return `¥${rechargeSummary.cashBalance || formatMoney(userStore.info?.cash_balance || 0)}`;
  }

  const storeBalance = userStore.info?.cash_balance;
  if (storeBalance !== undefined && storeBalance !== null && String(storeBalance).trim() !== '') {
    return `¥${formatMoney(storeBalance)}`;
  }

  return `¥${rechargeSummary.cashBalance || '0.00'}`;
});

function handleMobilePresetSelect(value: number) {
  mobileCustomMode.value = false;
  selectPreset(value);
}

function activateMobileCustomAmount() {
  mobileCustomMode.value = true;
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

async function handleGatewayCreate(method: RechargeGatewayOption) {
  selectPaymentGateway(paymentOptionKey(method));
  const confirmed = await new Promise<boolean>((resolve) => {
    const dialog = DialogPlugin.confirm({
      header: t('recharge.confirmTitle'),
      body: t('recharge.confirmBody', {
        method: method.name || method.label || t('recharge.pay'),
        amount: amountText.value,
      }),
      confirmBtn: t('finance.invoice.confirmPay'),
      cancelBtn: t('finance.invoice.notNow'),
      onConfirm: () => {
        dialog.destroy();
        resolve(true);
      },
      onCancel: () => {
        dialog.destroy();
        resolve(false);
      },
      onClose: () => {
        dialog.destroy();
        resolve(false);
      },
    });
  });
  if (!confirmed) return;
  await handleCreateOrder(false);
}

onMounted(() => {
  void loadPaymentGateways();
});
</script>
<style scoped lang="less">
.client-recharge {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  // padding 由 Starter 布局层统一提供
}

.recharge-stage {
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-1);
}

.recharge-panel {
  display: grid;
  grid-template-columns: minmax(0, 1.6fr) minmax(17rem, 0.75fr);
  gap: var(--td-comp-margin-xl);
  align-items: start;
  min-height: 21rem;
}

.panel-main {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-l);
}

.amount-presets {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
}

.preset-chip {
  min-width: 4.875rem;
}

.field-block {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.field-label {
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  font-weight: 600;
}

.amount-row,
.pay-methods {
  display: flex;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
  align-items: center;
}

.amount-input {
  width: min(100%, 18rem);
}

.amount-payable {
  display: inline-flex;
  gap: var(--td-comp-margin-xs);
  align-items: baseline;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);

  strong {
    color: var(--td-warning-color);
    font: var(--td-font-body-large);
    font-weight: 700;
  }
}

.pay-method {
  min-width: 13rem;
}

.recharge-empty-payment {
  max-width: 30rem;
}

.recharge-mobile {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-l);
  max-width: 100%;
}

.recharge-mobile__hero {
  padding: var(--td-comp-paddingTB-l) 0 var(--td-comp-paddingTB-s);
  text-align: center;

  h1 {
    margin: 0;
    color: var(--td-text-color-primary);
    font-size: 2rem;
    font-weight: 700;
    line-height: 1.2;
  }
}

.recharge-mobile__section {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
}

.mobile-balance-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  background: var(--td-brand-color-light);
  border: thin solid var(--td-brand-color);
  border-radius: var(--td-radius-medium);
}

.mobile-balance-card__label {
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-medium);
}

.mobile-balance-card__value {
  color: var(--td-brand-color);
  font: var(--td-font-title-large);
  font-weight: 700;
}

.recharge-mobile__label {
  font-size: 1.125rem;
  font-weight: 600;
}

.mobile-amount-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--td-comp-margin-s);
}

.mobile-select-card {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: 4.75rem;
  padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-s);
  color: var(--td-text-color-primary);
  cursor: pointer;
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  transition:
    border-color var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    background-color var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    box-shadow var(--td-anim-duration-base) var(--td-anim-time-fn-easing);

  &:hover,
  &:focus-visible {
    border-color: var(--td-brand-color);
    outline: 0;
  }

  &.is-active {
    background: var(--td-brand-color-light);
    border-color: var(--td-brand-color);
    box-shadow: inset 0 0 0 0.0625rem var(--td-brand-color);
  }
}

.mobile-select-card__value {
  font-size: 1.125rem;
  font-weight: 600;
}

.mobile-select-card__mark {
  position: absolute;
  top: 0.625rem;
  right: 0.625rem;
  font-size: 1rem;
}

.recharge-mobile__custom-field {
  margin-top: calc(var(--td-comp-margin-xs) * -1);
}

.amount-input--mobile {
  width: 100%;
}

.amount-payable--mobile {
  justify-content: space-between;
  width: 100%;
  padding: var(--td-comp-paddingTB-s) 0 0;

  strong {
    font-size: 1.125rem;
  }
}

.mobile-method-list {
  display: grid;
  gap: var(--td-comp-margin-s);
}

.pay-method-card {
  position: relative;
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: center;
  width: 100%;
  min-height: 4.75rem;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  color: var(--td-text-color-primary);
  background: var(--td-bg-color-component);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);

  &.is-active {
    background: var(--td-brand-color-light);
    border-color: var(--td-brand-color);
    box-shadow: inset 0 0 0 0.0625rem var(--td-brand-color);
  }
}

.pay-method-card--mobile {
  justify-content: flex-start;
}

.pay-method-card__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 2.5rem;
  height: 2.5rem;
  color: var(--td-brand-color);
  background: var(--td-brand-color-light);
  border-radius: var(--td-radius-medium);

  svg {
    width: 1.375rem;
    height: 1.375rem;
  }

  .pay-method-icon-image {
    width: 1.5rem;
    height: 1.5rem;
    object-fit: contain;
  }
}

// 桌面支付按钮里的自定义图标（http(s) 地址）与 tdesign 图标尺寸对齐
.pay-method .pay-method-icon-image {
  width: 1.125rem;
  height: 1.125rem;
  object-fit: contain;
  vertical-align: middle;
}

// 渠道品牌色（支付宝蓝 / 微信绿）；选中主色按钮内回退继承色保证可读性
.pay-channel-tone--alipay {
  color: #1677ff;
}

.pay-channel-tone--wechat {
  color: #07c160;
}

.pay-method.t-button--theme-primary {
  .pay-channel-tone--alipay,
  .pay-channel-tone--wechat {
    color: inherit;
  }
}

.pay-method-card__text {
  display: grid;
  gap: 0.125rem;
  min-width: 0;
  text-align: left;

  strong {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    font-weight: 600;
  }

  small {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.pay-method-card__check {
  position: absolute;
  top: 50%;
  right: var(--td-comp-paddingLR-m);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--td-brand-color);
  transform: translateY(-50%);
}

.mobile-agreement {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--td-comp-margin-s);
}

.mobile-agreement :deep(.t-checkbox) {
  flex: 1;
  min-width: 0;
}

.mobile-submit-button {
  min-height: 3.25rem;
}

.mobile-payment-meta {
  padding: var(--td-comp-paddingTB-s) 0 0;
}

.mobile-pay-helper {
  display: grid;
  gap: var(--td-comp-margin-s);
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  color: var(--td-brand-color);
  background: var(--td-brand-color-light);
  border: thin dashed var(--td-brand-color);
  border-radius: var(--td-radius-medium);

  p {
    margin: 0;
    font: var(--td-font-body-small);
  }
}

.qrcode-panel {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--td-comp-margin-m);
}

.qrcode-frame {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: center;
  /* 自适应：窄屏缩到可用宽度，宽屏最多 13.75rem，始终保持正方形 */
  width: min(13.75rem, 100%);
  height: auto;
  aspect-ratio: 1 / 1;
  padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  overflow: hidden;
  background: var(--td-bg-color-container);
  border: thin solid var(--td-border-color);
  border-radius: var(--td-radius-medium);
  box-shadow: var(--td-shadow-2);
  transition:
    border-color var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    box-shadow var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    transform var(--td-anim-duration-base) var(--td-anim-time-fn-easing);

  &.is-ready {
    border-color: var(--td-brand-color);
  }

  &.is-paid {
    border-color: var(--td-success-color);
    box-shadow: var(--td-shadow-3);
    transform: translateY(calc(-1 * var(--td-comp-margin-xxs)));
  }
}

.qrcode-svg {
  position: relative;
  z-index: 1;
  width: 100%;
  height: 100%;
  max-width: 100%;
  max-height: 100%;
  transition:
    opacity var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    transform var(--td-anim-duration-base) var(--td-anim-time-fn-easing);

  &.is-muted {
    opacity: 0.12;
    transform: scale(0.92);
  }
}

/* 上游直接给图片时不要拉伸变形：等比装进方框，留白居中 */
.qrcode-image {
  position: relative;
  z-index: 1;
  width: 100%;
  height: 100%;
  object-fit: contain;
  border-radius: calc(var(--td-radius-medium) / 2);
}

.qrcode-success {
  position: absolute;
  inset: 0;
  z-index: 2;
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
  align-items: center;
  justify-content: center;
  color: var(--td-success-color);
  text-align: center;

  strong {
    color: var(--td-success-color);
    font: var(--td-font-title-large);
    font-weight: 700;
  }

  small {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
  }
}

.success-icon,
.empty-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  border-radius: var(--td-radius-round);
}

.success-icon {
  width: var(--td-comp-size-xxxl);
  height: var(--td-comp-size-xxxl);
  color: var(--td-bg-color-container);
  font: var(--td-font-headline-large);
  background: var(--td-success-color);
  box-shadow: var(--td-shadow-2);
}

.qrcode-empty {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
  align-items: center;
  color: var(--td-text-color-secondary);
  text-align: center;

  p {
    max-width: 9.5rem;
    margin: 0;
    font: var(--td-font-body-small);
  }
}

.empty-icon {
  width: var(--td-comp-size-xxxl);
  height: var(--td-comp-size-xxxl);
  color: var(--td-brand-color);
  font: var(--td-font-headline-large);
  background: var(--td-brand-color-light);
}

.qrcode-meta {
  width: 100%;
  max-width: min(17.5rem, 100%);
}

.qrcode-title,
.qrcode-subtitle {
  text-align: center;
}

.qrcode-title {
  margin: 0;
  color: var(--td-text-color-primary);
  font: var(--td-font-body-medium);
  font-weight: 600;
}

.qrcode-subtitle {
  margin: var(--td-comp-margin-xxs) 0 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  /* 提示是一整句话，窄屏要能自然换行，不能被二维码区的固定宽度截断 */
  line-height: 1.7;
  text-wrap: pretty;
  word-break: break-word;
}

.meta-row {
  display: flex;
  gap: var(--td-comp-margin-s);
  align-items: center;
  justify-content: space-between;
  padding: var(--td-comp-paddingTB-s) 0;
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
  border-bottom: thin dashed var(--td-border-color);

  strong {
    min-width: 0;
    overflow: hidden;
    color: var(--td-text-color-primary);
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.payment-success-enter-active,
.payment-success-leave-active {
  transition:
    opacity var(--td-anim-duration-base) var(--td-anim-time-fn-easing),
    transform var(--td-anim-duration-base) var(--td-anim-time-fn-easing);
}

.payment-success-enter-from,
.payment-success-leave-to {
  opacity: 0;
  transform: translateY(var(--td-comp-margin-xs)) scale(0.96);
}

@media (max-width: @screen-lg-rem) {
  .recharge-panel {
    grid-template-columns: 1fr;
  }
}

@media (width < @screen-sm-rem) {
  .recharge-panel {
    grid-template-columns: 1fr;
  }

  .recharge-stage :deep(.t-card__body) {
    padding: var(--td-comp-paddingTB-l) var(--td-comp-paddingLR-l);
  }

  .recharge-mobile__hero {
    padding-top: 0;
  }

  /* 二维码在小屏上别顶着卡片边，也别把两侧内容挤窄 */
  .qrcode-panel {
    gap: var(--td-comp-margin-s);
  }

  .qrcode-frame {
    width: min(11.25rem, 100%);
  }
}

@media (width <= 30rem) {
  .recharge-stage :deep(.t-card__body) {
    padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
  }

  .recharge-mobile {
    gap: var(--td-comp-margin-m);
  }

  .recharge-mobile__hero h1 {
    font-size: 1.75rem;
  }

  /* 手机上二维码要够大才扫得动，但不能溢出屏幕 */
  .qrcode-frame {
    width: min(12.5rem, 100%);
  }
}

@media (width <= 22rem) {
  .mobile-amount-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .mobile-agreement {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
