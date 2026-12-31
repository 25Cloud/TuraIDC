<template>
  <finance-detail-layout
    class="order-detail-page"
    :title="$t('client.orderDetail.orderDetail')"
    back-to="/client/orders"
    :back-label="$t('client.orderDetail.backToOrders')"
    :number="detail?.order_no"
    :number-label="$t('client.orderDetail.orderNo')"
    :refresh-label="$t('client.orderDetail.refresh')"
    :loading-text="$t('client.orderDetail.loading')"
    :failure-text="$t('finance.messages.orderDetailLoadFailed')"
    :loading="loading"
    :busy="canceling"
    :ready="!!detail"
    @refresh="loadDetail(orderId)"
  >
    <template #status>
      <status-tag v-if="detail" :status-map="ORDER_STATUS_MAP" :status="Number(detail.status)" />
    </template>
    <template #actions>
      <a-button type="outline" @click="printCurrentPage">
        <template #icon><print-icon /></template>
        {{ $t('common.print') }}
      </a-button>
      <a-button
        v-if="detail && Number(detail.status) === 0"
        status="danger"
        type="outline"
        :loading="canceling"
        :disabled="loading"
        @click="cancelOrder()"
      >
        {{ $t('client.orderDetail.cancelOrder') }}
      </a-button>
      <a-button v-if="canPayDetail" type="primary" :disabled="loading || canceling" @click="goPayDetail">
        {{ $t('client.orderDetail.goPay') }}
      </a-button>
    </template>

    <a-tabs v-if="detail" v-model:active-key="activeTab" class="detail-tabs" :header-padding="false">
      <a-tab-pane key="basic" :title="$t('client.orderDetail.basicTab')">
        <div class="detail-kv-grid">
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.orderType') }}</span>
            <strong>{{ detail.type_label || '--' }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.productName') }}</span>
            <strong>{{ orderProductDisplay(detail) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.billingCycle') }}</span>
            <strong>{{ billingCycleLabel(detail.billing_cycle) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.orderAmount') }}</span>
            <strong>¥{{ formatMoney(detail.amount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.discountAmount') }}</span>
            <strong>¥{{ formatMoney(detail.discount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.paidAmount') }}</span>
            <strong>¥{{ formatMoney(detail.paid_amount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.quantity') }}</span>
            <strong>{{ detail.quantity ?? 1 }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.orderDetail.createdAt') }}</span>
            <strong>{{ detail.created_at || '--' }}</strong>
          </div>
          <div v-if="detail.paid_at" class="detail-kv-item">
            <span>{{ $t('client.orderDetail.paidAt') }}</span>
            <strong>{{ detail.paid_at }}</strong>
          </div>
          <div v-if="detail.coupon_code" class="detail-kv-item">
            <span>{{ $t('client.orderDetail.coupon') }}</span>
            <strong>{{ detail.coupon?.name || detail.coupon_code }}</strong>
          </div>
          <div v-if="detail.remark" class="detail-kv-item detail-kv-item--wide">
            <span>{{ $t('client.orderDetail.remark') }}</span>
            <strong>{{ detail.remark }}</strong>
          </div>
        </div>
      </a-tab-pane>

      <a-tab-pane v-if="showConfigTab" key="config" :title="$t('client.orderDetail.configTab')">
        <section v-for="group in configGroups" :key="group.title" class="order-section">
          <h3>{{ group.title }}</h3>
          <div class="snapshot-line-list">
            <div v-for="(item, index) in group.items" :key="index" class="snapshot-line-item">
              <span>{{ item.label }}</span>
              <strong>{{ item.value }}</strong>
            </div>
          </div>
        </section>
        <div v-if="!configGroups.length" class="related-empty">{{ $t('client.orderDetail.noConfigSnapshot') }}</div>
      </a-tab-pane>

      <a-tab-pane key="related" :title="$t('client.orderDetail.relatedTab')">
        <!-- 关联账单 -->
        <section v-if="detail.invoice" class="related-section">
          <h3>{{ $t('client.orderDetail.relatedInvoice') }}</h3>
          <div class="detail-kv-grid">
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.invoiceNo') }}</span>
              <router-link v-if="detail.invoice.id" class="detail-link" :to="`/client/invoices/${detail.invoice.id}`">
                {{ detail.invoice.invoice_no || '--' }}
              </router-link>
              <strong v-else>{{ detail.invoice.invoice_no || '--' }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.invoiceStatus') }}</span>
              <status-tag :status-map="INVOICE_STATUS_MAP" :status="Number(detail.invoice.status)" />
            </div>
          </div>
        </section>
        <div v-else class="related-empty">{{ $t('client.orderDetail.noRelatedInvoice') }}</div>

        <!-- 关联服务 -->
        <section v-if="detail.service" class="related-section">
          <h3>{{ $t('client.orderDetail.relatedService') }}</h3>
          <div class="detail-kv-grid">
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.instanceId') }}</span>
              <strong>{{ detail.service.instance_id || '--' }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.hostname') }}</span>
              <strong>{{ detail.service.hostname || '--' }}</strong>
            </div>
          </div>
        </section>
        <div v-else class="related-empty">{{ $t('client.orderDetail.noRelatedService') }}</div>

        <!-- 优惠券 -->
        <section v-if="detail.coupon" class="related-section">
          <h3>{{ $t('client.orderDetail.couponUsage') }}</h3>
          <div class="detail-kv-grid">
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.couponCode') }}</span>
              <strong>{{ detail.coupon.code || '--' }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('client.orderDetail.couponName') }}</span>
              <strong>{{ detail.coupon.name || '--' }}</strong>
            </div>
          </div>
        </section>
      </a-tab-pane>
    </a-tabs>
  </finance-detail-layout>
</template>
<script setup lang="ts">
import { IconPrinter as PrintIcon } from '@arco-design/web-vue/es/icon';
import { billingCycleLabel as billingCycleLabelOf } from '@shared/billingCycle';
import { INVOICE_STATUS_MAP, ORDER_STATUS_MAP } from '@turaidc/shared/statusConfig';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import StatusTag from '@/components/state/StatusTag.vue';
import { formatMoney, orderProductDisplay, useOrderDetail } from '@/domains/finance/useOrders';
import { configValueLabelMap, flattenSnapshot } from '@/domains/finance/useRecords';
import { t } from '@/locales';
import { printCurrentPage } from '@/utils/print';

import FinanceDetailLayout from '../FinanceDetailLayout.vue';

const route = useRoute();
const router = useRouter();
const activeTab = ref('basic');
const { loading, canceling, detail, loadDetail, invalidateDetail, cancelOrder } = useOrderDetail();

const showConfigTab = computed(() => {
  const type = String(detail.value?.type || '').toLowerCase();
  return ['new', 'normal'].includes(type);
});
const configSnapshotView = computed(() => {
  const row = detail.value;
  if (!row) return [];
  return flattenSnapshot(row.config_snapshot as Record<string, unknown> | undefined, configValueLabelMap(row));
});
const pricingSnapshotView = computed(() =>
  flattenSnapshot(detail.value?.config_pricing_snapshot as Record<string, unknown> | undefined),
);

const configGroups = computed(() =>
  [
    { title: t('client.orderDetail.configSnapshot'), items: configSnapshotView.value },
    { title: t('client.orderDetail.configPricing'), items: pricingSnapshotView.value },
  ].filter((group) => group.items.length),
);

const payableInvoiceId = computed(() => {
  const id = Number(detail.value?.invoice?.id || detail.value?.invoice_id || 0);
  return Number.isFinite(id) && id > 0 ? id : 0;
});
const canPayDetail = computed(() => Number(detail.value?.status) === 0 && payableInvoiceId.value > 0);

function goPayDetail() {
  if (payableInvoiceId.value > 0) {
    router.push(`/client/invoices/${payableInvoiceId.value}/pay`);
  }
}

const orderId = computed(() => Number(route.params.id || 0));

function billingCycleLabel(value?: string) {
  if (!value) return '--';
  return billingCycleLabelOf(value, value);
}

watch(
  orderId,
  (id) => {
    activeTab.value = 'basic';
    invalidateDetail();
    if (id > 0) void loadDetail(id);
  },
  { immediate: true },
);
</script>
<style scoped lang="less">
@import '../finance-detail.less';

/* 占位提示用次级文字色（main 对比度修正；共享 finance-detail.less 不在本次改写范围） */
.related-empty {
  color: var(--color-text-2);
}
</style>
