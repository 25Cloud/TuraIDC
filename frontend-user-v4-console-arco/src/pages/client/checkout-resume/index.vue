<template>
  <section class="checkout-resume-page">
    <a-card class="checkout-resume-card" :bordered="false">
      <loading-state :loading="status === 'loading'" :text="$t('checkoutResume.titleCreating')">
        <div class="checkout-resume-state">
          <a-tag :color="statusTheme">{{ statusLabel }}</a-tag>
          <h1>{{ title }}</h1>
          <p>{{ description }}</p>

          <div v-if="payloadRows.length" class="checkout-payload">
            <div v-for="item in payloadRows" :key="item.label" class="checkout-payload__row">
              <span>{{ item.label }}</span>
              <strong>{{ item.value }}</strong>
            </div>
          </div>

          <div class="checkout-actions">
            <a-button v-if="status === 'error'" type="primary" @click="resumeCheckout">
              {{ $t('checkoutResume.recreate') }}
            </a-button>
            <a-button v-if="status === 'empty'" type="primary" @click="openProducts">{{
              $t('checkoutResume.browse')
            }}</a-button>
            <a-button v-if="status !== 'loading'" type="outline" @click="openInvoices">{{
              $t('checkoutResume.toFinance')
            }}</a-button>
          </div>
        </div>
      </loading-state>
    </a-card>
  </section>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { computed, onMounted, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import LoadingState from '@/components/state/LoadingState.vue';
import { formatBillingCycle } from '@/domains/finance/useRecords';
import { t } from '@/locales';
import { isHandledRequestError } from '@/utils/error';
import { openPublicProducts } from '@/utils/publicSite';
import type { PendingWebsiteCheckout } from '@/utils/websiteCheckout';
import {
  clearPendingWebsiteCheckout,
  decodePendingWebsiteCheckout,
  getPendingWebsiteCheckout,
  savePendingWebsiteCheckout,
} from '@/utils/websiteCheckout';

type ResumeStatus = 'loading' | 'empty' | 'error';

const route = useRoute();
const router = useRouter();

const status = ref<ResumeStatus>('loading');
const errorMessage = ref('');
const pendingCheckout = ref<PendingWebsiteCheckout | null>(null);

const orderPayload = computed(() => {
  const payload = pendingCheckout.value?.orderPayload;
  return payload && typeof payload === 'object' ? payload : null;
});

const statusTheme = computed(() => {
  if (status.value === 'error') return 'red';
  if (status.value === 'empty') return 'orange';
  return 'arcoblue';
});

const statusLabel = computed(() => {
  if (status.value === 'error') return t('checkoutResume.statusError');
  if (status.value === 'empty') return t('checkoutResume.statusEmpty');
  return t('checkoutResume.statusCreating');
});

const title = computed(() => {
  if (status.value === 'error') return t('checkoutResume.titleError');
  if (status.value === 'empty') return t('checkoutResume.titleEmpty');
  return t('checkoutResume.titleCreating');
});

const description = computed(() => {
  if (status.value === 'error') {
    return errorMessage.value || t('checkoutResume.descError');
  }
  if (status.value === 'empty') {
    return t('checkoutResume.descEmpty');
  }
  return t('checkoutResume.descCreating');
});

const payloadRows = computed(() => {
  const payload = orderPayload.value || {};
  const rows = [
    { label: t('checkoutResume.source'), value: pendingCheckout.value?.source },
    { label: t('checkoutResume.product'), value: payload.product_id },
    { label: t('checkoutResume.billingCycle'), value: formatBillingCycle(payload.billing_cycle) },
    { label: t('checkoutResume.quantity'), value: payload.quantity },
  ];

  return rows
    .filter((item) => item.value !== undefined && item.value !== null && String(item.value).trim() !== '')
    .map((item) => ({ label: item.label, value: String(item.value) }));
});

function resolveQueryPendingCouponId() {
  const raw = Array.isArray(route.query.pending_coupon_id)
    ? route.query.pending_coupon_id[0]
    : route.query.pending_coupon_id;
  const id = Number(raw || 0);
  return Number.isFinite(id) && id > 0 ? id : 0;
}

function applyPendingCouponFromQuery(payload: PendingWebsiteCheckout | null) {
  const couponId = resolveQueryPendingCouponId();

  if (!couponId || !payload?.orderPayload || typeof payload.orderPayload !== 'object') {
    return payload;
  }

  return {
    ...payload,
    orderPayload: {
      ...payload.orderPayload,
      user_coupon_id: couponId,
    },
  };
}

function resolvePendingCheckout() {
  const queryPayload = typeof route.query.checkout_payload === 'string' ? route.query.checkout_payload : '';
  const decodedPayload = applyPendingCouponFromQuery(decodePendingWebsiteCheckout(queryPayload));

  if (decodedPayload) {
    savePendingWebsiteCheckout(decodedPayload);
    pendingCheckout.value = decodedPayload;
    return;
  }

  const storedPayload = applyPendingCouponFromQuery(getPendingWebsiteCheckout());
  if (storedPayload) {
    savePendingWebsiteCheckout(storedPayload);
  }
  pendingCheckout.value = storedPayload;
}

function openProducts() {
  openPublicProducts();
}

function openInvoices() {
  router.push('/client/invoices');
}

async function resumeCheckout() {
  if (!orderPayload.value) {
    status.value = 'empty';
    return;
  }

  status.value = 'loading';
  errorMessage.value = '';

  try {
    const response = await clientApi.createInvoice(orderPayload.value, {
      headers: pendingCheckout.value?.idempotencyKey
        ? { 'X-Idempotency-Key': pendingCheckout.value.idempotencyKey }
        : undefined,
    });
    const invoiceId = Number(response.data?.id || response.data?.invoice?.id || 0);
    clearPendingWebsiteCheckout();
    Message.success(t('checkoutResume.created'));
    await router.replace(invoiceId > 0 ? `/client/invoices/${invoiceId}/pay` : '/client/invoices');
  } catch (error) {
    status.value = 'error';
    // 拦截器已弹过提示（含 40301 账户策略补齐对话框）时，不再把同一条文案铺到页面上
    errorMessage.value = isHandledRequestError(error)
      ? ''
      : error instanceof Error
        ? error.message
        : t('checkoutResume.createFailed');
  }
}

onMounted(async () => {
  resolvePendingCheckout();
  if (!orderPayload.value) {
    status.value = 'empty';
    return;
  }

  await resumeCheckout();
});
</script>
<style scoped lang="less">
.checkout-resume-page {
  display: flex;
  align-items: center;
  justify-content: center;
  min-height: calc(100vh - 128px);
  // padding 由 Starter 布局层统一提供
}

.checkout-resume-card {
  width: min(100%, 44rem);
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
  box-shadow: var(--shadow-1-down);
}

.checkout-resume-state {
  display: flex;
  flex-direction: column;
  gap: 16px;
  align-items: center;
  padding: 32px 32px;
  text-align: center;

  h1 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 20px;
  }

  p {
    max-width: 34rem;
    margin: 0;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 1.5;
  }
}

.checkout-payload {
  display: grid;
  width: min(100%, 28rem);
  overflow: hidden;
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
}

.checkout-payload__row {
  display: grid;
  grid-template-columns: minmax(6rem, 0.4fr) minmax(0, 1fr);
  gap: 8px;
  padding: 8px 16px;
  border-bottom: thin solid var(--color-border-2);

  &:last-child {
    border-bottom: 0;
  }

  span {
    color: var(--color-text-2);
    font-size: 12px;
    text-align: left;
  }

  strong {
    min-width: 0;
    overflow-wrap: anywhere;
    color: var(--color-text-1);
    font-size: 12px;
    font-weight: 600;
    text-align: right;
  }
}

.checkout-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  justify-content: center;
}

@media (width < @screen-sm-rem) {
  .checkout-resume-page {
    align-items: stretch;
    min-height: auto;
  }

  .checkout-resume-state {
    align-items: stretch;
    padding: 24px 16px;
    text-align: left;
  }

  .checkout-payload {
    width: 100%;
  }

  .checkout-payload__row {
    grid-template-columns: 1fr;
  }

  .checkout-payload__row strong {
    text-align: left;
  }

  .checkout-actions :deep(.arco-btn) {
    width: 100%;
  }
}
</style>
