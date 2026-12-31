<template>
  <finance-detail-layout
    class="payment-detail-page"
    :title="$t('paymentDetail.recordDetail')"
    back-to="/client/payments"
    :back-label="$t('paymentDetail.backToPayments')"
    :number="detail?.payment_no"
    :number-label="$t('paymentDetail.merchantOrderNo')"
    :refresh-label="$t('paymentDetail.refresh')"
    :loading-text="$t('paymentDetail.loading')"
    :failure-text="$t('finance.messages.detailLoadFailed')"
    :loading="loading"
    :ready="!!detail"
    @refresh="loadPayment()"
  >
    <template #status>
      <status-tag v-if="detail" :status-map="PAYMENT_STATUS_MAP" :status="Number(detail.status)" />
    </template>

    <div v-if="detail" class="payment-detail-content">
      <section class="related-section" aria-labelledby="payment-info-heading">
        <h2 id="payment-info-heading">{{ $t('paymentDetail.paymentInfo') }}</h2>
        <div class="detail-kv-grid">
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.thirdPartyOrderNo') }}</span>
            <strong>{{ detail.trade_no || '--' }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.paymentAmount') }}</span>
            <strong>¥{{ formatMoney(detail.amount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.gateway') }}</span>
            <strong>{{ gatewayDisplay(detail) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.createdAt') }}</span>
            <strong>{{ detail.created_at || '--' }}</strong>
          </div>
          <div v-if="detail.paid_at" class="detail-kv-item">
            <span>{{ $t('paymentDetail.paidAt') }}</span>
            <strong>{{ detail.paid_at }}</strong>
          </div>
        </div>
      </section>

      <section v-if="detail.invoice" class="related-section" aria-labelledby="payment-invoice-heading">
        <h2 id="payment-invoice-heading">{{ $t('paymentDetail.relatedInvoice') }}</h2>
        <div class="detail-kv-grid">
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.invoiceNo') }}</span>
            <router-link v-if="detail.invoice.id" class="detail-link" :to="`/client/invoices/${detail.invoice.id}`">
              {{ detail.invoice.invoice_no || '--' }}
            </router-link>
            <strong v-else>{{ detail.invoice.invoice_no || '--' }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.invoiceStatus') }}</span>
            <status-tag :status-map="INVOICE_STATUS_MAP" :status="Number(detail.invoice.status)" />
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('paymentDetail.invoiceAmount') }}</span>
            <strong>¥{{ formatMoney(detail.invoice.amount) }}</strong>
          </div>
          <div v-if="detail.invoice.paid_amount != null && detail.invoice.paid_amount !== ''" class="detail-kv-item">
            <span>{{ $t('paymentDetail.paidAmount') }}</span>
            <strong>¥{{ formatMoney(detail.invoice.paid_amount) }}</strong>
          </div>
        </div>
      </section>
    </div>
  </finance-detail-layout>
</template>
<script setup lang="ts">
import { INVOICE_STATUS_MAP, PAYMENT_STATUS_MAP } from '@shared/statusConfig';
import { computed, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import clientApi from '@/api/client';
import StatusTag from '@/components/state/StatusTag.vue';
import { formatMoney, gatewayDisplay } from '@/domains/finance/useRecords';
import type { PaymentRecord } from '@/types/client';

import FinanceDetailLayout from '../FinanceDetailLayout.vue';

const route = useRoute();
const loading = ref(false);
const detail = ref<PaymentRecord | null>(null);

const paymentId = computed(() => Number(route.params.id || 0));

// 并发守卫：快速切换支付详情时丢弃晚返回的旧请求结果。
let requestSeq = 0;

async function loadPayment(id = paymentId.value) {
  const seq = ++requestSeq;
  if (!Number.isInteger(id) || id <= 0) {
    detail.value = null;
    loading.value = false;
    return;
  }
  loading.value = true;
  try {
    const res = await clientApi.paymentDetail(id);
    if (seq !== requestSeq) {
      return;
    }
    detail.value = res.data || null;
  } catch {
    if (seq !== requestSeq) {
      return;
    }
    detail.value = null;
  } finally {
    if (seq === requestSeq) {
      loading.value = false;
    }
  }
}

watch(
  paymentId,
  (id) => {
    detail.value = null;
    void loadPayment(id);
  },
  { immediate: true },
);
</script>
<style scoped lang="less">
@import '../finance-detail.less';

.payment-detail-content {
  container-type: inline-size;
  margin-top: var(--fs-content-inset);
  padding: var(--fs-content-inset);
  background: var(--color-bg-2);
  box-shadow: var(--fs-panel-shadow);

  h2 {
    margin: 0 0 16px;
    font-size: 14px;
    line-height: 22px;
    font-weight: 600;
  }
}
</style>
