<template>
  <finance-detail-layout
    class="invoice-detail-page"
    :title="$t('client.invoiceDetail.invoiceDetail')"
    back-to="/client/invoices"
    :back-label="$t('client.invoiceDetail.backToInvoices')"
    :number="detail?.invoice_no"
    :number-label="$t('client.invoiceDetail.invoiceNo')"
    :refresh-label="$t('client.invoiceDetail.refresh')"
    :loading-text="$t('client.invoiceDetail.loading')"
    :failure-text="$t('finance.messages.invoiceDetailLoadFailed')"
    :loading="loading"
    :ready="!!detail"
    @refresh="loadInvoice()"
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
        v-if="detail && isPayableInvoice(detail)"
        type="primary"
        :disabled="loading"
        @click="router.push(`/client/invoices/${detail.id}/pay`)"
      >
        {{ $t('client.invoiceDetail.goPay') }}
      </a-button>
    </template>

    <a-tabs v-if="detail" v-model:active-key="activeTab" class="detail-tabs" :header-padding="false">
      <a-tab-pane key="basic" :title="$t('client.invoiceDetail.basicTab')">
        <div class="detail-kv-grid">
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.invoiceType') }}</span>
            <strong>{{ detail.type_label || typeLabel(detail.type) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.invoiceAmount') }}</span>
            <strong>¥{{ formatMoney(detail.amount) }}</strong>
          </div>
          <div v-if="Number(detail.discount || 0) > 0" class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.discountAmount') }}</span>
            <strong class="detail-kv-discount">-¥{{ formatMoney(detail.discount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.paidAmount') }}</span>
            <strong>¥{{ formatMoney(detail.paid_amount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.payableAmount') }}</span>
            <strong>¥{{ formatMoney(detail.payable_amount) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.billingCycle') }}</span>
            <strong>{{ billingCycleLabel(detail.billing_cycle) }}</strong>
          </div>
          <div class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.createdAt') }}</span>
            <strong>{{ detail.created_at || '--' }}</strong>
          </div>
          <div v-if="detail.due_date" class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.dueDate') }}</span>
            <strong>{{ detail.due_date }}</strong>
          </div>
          <div v-if="detail.paid_at" class="detail-kv-item">
            <span>{{ $t('client.invoiceDetail.paidAt') }}</span>
            <strong>{{ detail.paid_at }}</strong>
          </div>
        </div>
      </a-tab-pane>

      <a-tab-pane key="related" :title="$t('client.invoiceDetail.relatedOrderTab')">
        <!-- 关联订单 -->
        <section v-if="detail.order" class="related-section">
          <h3>{{ $t('client.invoiceDetail.relatedOrderTitle') }}</h3>
          <div class="detail-kv-grid">
            <div class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.orderNo') }}</span>
              <router-link v-if="detail.order.id" class="detail-link" :to="`/client/orders/${detail.order.id}`">
                {{ detail.order.order_no || '--' }}
              </router-link>
              <strong v-else>{{ detail.order.order_no || '--' }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.orderType') }}</span>
              <strong>{{ detail.order.type_label || '--' }}</strong>
            </div>
            <div class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.orderStatus') }}</span>
              <status-tag :status-map="ORDER_STATUS_MAP" :status="Number(detail.order.status)" />
            </div>
          </div>
        </section>
        <div v-else class="related-empty">{{ $t('client.invoiceDetail.noRelatedOrder') }}</div>

        <!-- 优惠券 -->
        <section v-if="detail.coupon_code || detail.coupon" class="related-section">
          <h3>{{ $t('client.invoiceDetail.couponUsage') }}</h3>
          <div class="detail-kv-grid">
            <div v-if="detail.coupon_code" class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.couponCode') }}</span>
              <strong>{{ detail.coupon_code }}</strong>
            </div>
            <div v-if="couponName" class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.coupon') }}</span>
              <strong>{{ couponName }}</strong>
            </div>
            <div v-if="couponDiscountLabel" class="detail-kv-item">
              <span>{{ $t('client.invoiceDetail.couponDiscount') }}</span>
              <strong>{{ couponDiscountLabel }}</strong>
            </div>
          </div>
        </section>
      </a-tab-pane>

      <a-tab-pane key="items" :title="$t('client.invoiceDetail.itemsTab')">
        <div v-if="isMobile && invoiceItems.length" class="mobile-lines">
          <dl v-for="(item, index) in invoiceItems" :key="item.id ?? index">
            <dt>{{ $t('invoiceDetail.item') }}</dt>
            <dd>{{ item.description || '--' }}</dd>
            <dt>{{ $t('invoiceDetail.quantity') }}</dt>
            <dd>{{ formatQuantity(item.quantity) }}</dd>
            <dt>{{ $t('invoiceDetail.unitPrice') }}</dt>
            <dd>¥{{ formatMoney(item.unit_price) }}</dd>
            <dt>{{ $t('invoiceDetail.discount') }}</dt>
            <dd>{{ Number(item.discount_amount) > 0 ? `-¥${formatMoney(item.discount_amount)}` : '--' }}</dd>
            <dt>{{ $t('invoiceDetail.subtotal') }}</dt>
            <dd>¥{{ formatMoney(item.amount) }}</dd>
          </dl>
        </div>
        <a-table
          v-else-if="invoiceItems.length"
          :data="invoiceItems"
          :columns="itemColumns"
          :pagination="false"
          row-key="id"
          hoverable
        >
          <template #description="{ record: row }">{{ row.description || '--' }}</template>
          <template #quantity="{ record: row }">{{ formatQuantity(row.quantity) }}</template>
          <template #unitPrice="{ record: row }">¥{{ formatMoney(row.unit_price) }}</template>
          <template #discountAmount="{ record: row }">
            {{ Number(row.discount_amount || 0) > 0 ? `-¥${formatMoney(row.discount_amount)}` : '--' }}
          </template>
          <template #amount="{ record: row }">¥{{ formatMoney(row.amount) }}</template>
        </a-table>
        <div v-else class="related-empty">{{ $t('client.invoiceDetail.noItems') }}</div>
      </a-tab-pane>

      <a-tab-pane key="payments" :title="$t('client.invoiceDetail.paymentsTab')">
        <div v-if="isMobile && paymentRecords.length" class="mobile-lines">
          <dl v-for="payment in paymentRecords" :key="payment.id">
            <dt>{{ $t('invoiceDetail.merchantOrderNo') }}</dt>
            <dd>{{ payment.payment_no || '--' }}</dd>
            <dt>{{ $t('invoiceDetail.thirdPartyOrderNo') }}</dt>
            <dd>{{ payment.trade_no || '--' }}</dd>
            <dt>{{ $t('invoiceDetail.channel') }}</dt>
            <dd>{{ paymentGatewayDisplay(payment) }}</dd>
            <dt>{{ $t('invoiceDetail.amount') }}</dt>
            <dd>¥{{ formatMoney(payment.amount) }}</dd>
            <dt>{{ $t('common.status') }}</dt>
            <dd><status-tag :status-map="PAYMENT_STATUS_MAP" :status="Number(payment.status)" /></dd>
            <dt>{{ $t('invoiceDetail.paidAt') }}</dt>
            <dd>{{ payment.paid_at || '--' }}</dd>
          </dl>
        </div>
        <div v-else-if="paymentRecords.length">
          <a-table :data="paymentRecords" :columns="paymentColumns" :pagination="false" row-key="id" hoverable>
            <template #amount="{ record: row }">¥{{ formatMoney(row.amount) }}</template>
            <template #status="{ record: row }">
              <status-tag :status-map="PAYMENT_STATUS_MAP" :status="Number(row.status)" />
            </template>
            <template #gateway="{ record: row }">{{ paymentGatewayDisplay(row) }}</template>
          </a-table>
        </div>
        <div v-else class="related-empty">{{ $t('client.invoiceDetail.noPayments') }}</div>
      </a-tab-pane>
    </a-tabs>
  </finance-detail-layout>
</template>
<script setup lang="ts">
import type { TableColumnData } from '@arco-design/web-vue';
import { IconPrinter as PrintIcon } from '@arco-design/web-vue/es/icon';
import { INVOICE_STATUS_MAP, ORDER_STATUS_MAP, PAYMENT_STATUS_MAP } from '@turaidc/shared/statusConfig';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import StatusTag from '@/components/state/StatusTag.vue';
import { useDeviceLayout } from '@/composables/useDeviceLayout';
import { formatMoney, isPayableInvoice } from '@/domains/finance/useInvoices';
import { formatBillingCycle } from '@/domains/finance/useRecords';
import { t } from '@/locales';
import type { InvoiceItemInfo, InvoiceRecord } from '@/types/client';
import { printCurrentPage } from '@/utils/print';

import FinanceDetailLayout from '../FinanceDetailLayout.vue';

const { isMobile } = useDeviceLayout();
const route = useRoute();
const router = useRouter();
const loading = ref(false);
const detail = ref<InvoiceRecord | null>(null);
const activeTab = ref('basic');

const invoiceId = computed(() => Number(route.params.id || 0));

function billingCycleLabel(value?: string) {
  return formatBillingCycle(value);
}

function typeLabel(type?: string) {
  const map: Record<string, string> = {
    new: t('invoiceDetail.typeNew'),
    normal: t('invoiceDetail.typeNew'),
    renew: t('invoiceDetail.typeRenew'),
    upgrade: t('invoiceDetail.typeUpgrade'),
    recharge: t('invoiceDetail.typeRecharge'),
    deduction: t('invoiceDetail.typeDeduction'),
    referral_credit: t('invoiceDetail.typeReferralCredit'),
    manual: t('invoiceDetail.typeManual'),
  };
  return type ? map[type] || type : '--';
}

const paymentRecords = computed(() => {
  const payments = detail.value?.payments;
  if (!Array.isArray(payments)) return [];
  return payments;
});

// 明细行由后端 InvoiceService::buildInvoiceItems 透出，
// 含数量 / 单价 / 行优惠；此前只在后端落库、前端从不展示。
const invoiceItems = computed<InvoiceItemInfo[]>(() => {
  const items = detail.value?.items;
  if (!Array.isArray(items)) return [];
  return items;
});

const couponName = computed(() => {
  const coupon = detail.value?.coupon;
  if (!coupon || typeof coupon !== 'object') return '';
  return String((coupon as Record<string, unknown>).name || '');
});

const couponDiscountLabel = computed(() => {
  const coupon = detail.value?.coupon;
  if (!coupon || typeof coupon !== 'object') return '';
  const record = coupon as Record<string, unknown>;
  const label = String(record.discount_label || '').trim();
  if (label) return label;
  const type = String(record.discount_type || '');
  const value = String(record.discount_value ?? record.discount_amount ?? '').trim();
  if (!type || !value) return '';
  return type === 'percent' ? `${value}%` : `¥${value}`;
});

function formatQuantity(value: unknown) {
  const num = Number(value || 0);
  return Number.isInteger(num) ? String(num) : num.toFixed(2);
}

const itemColumns: TableColumnData[] = [
  { dataIndex: 'description', slotName: 'description', title: t('invoiceDetail.item'), minWidth: 224 },
  { dataIndex: 'quantity', slotName: 'quantity', title: t('invoiceDetail.quantity'), width: 112 },
  { dataIndex: 'unitPrice', slotName: 'unitPrice', title: t('invoiceDetail.unitPrice'), width: 128, align: 'right' },
  {
    dataIndex: 'discountAmount',
    slotName: 'discountAmount',
    title: t('invoiceDetail.discount'),
    width: 128,
    align: 'right',
  },
  { dataIndex: 'amount', slotName: 'amount', title: t('invoiceDetail.subtotal'), width: 128, align: 'right' },
];

function paymentGatewayDisplay(row: Record<string, unknown>) {
  return String(row.gateway_label || row.gateway_key || row.gateway || '--');
}

const paymentColumns: TableColumnData[] = [
  { dataIndex: 'payment_no', title: t('invoiceDetail.merchantOrderNo'), minWidth: 160 },
  { dataIndex: 'trade_no', title: t('invoiceDetail.thirdPartyOrderNo'), minWidth: 192 },
  { dataIndex: 'gateway', slotName: 'gateway', title: t('invoiceDetail.channel'), width: 128 },
  { dataIndex: 'amount', slotName: 'amount', title: t('invoiceDetail.amount'), width: 128, align: 'right' },
  { dataIndex: 'status', slotName: 'status', title: t('common.status'), width: 128 },
  { dataIndex: 'paid_at', title: t('invoiceDetail.paidAt'), minWidth: 192 },
];

// 并发守卫：快速切换发票详情时丢弃晚返回的旧请求结果。
let requestSeq = 0;

async function loadInvoice(id = invoiceId.value) {
  const validId = Number(id);
  if (!Number.isInteger(validId) || validId <= 0) {
    // 无效 ID（0/负数/NaN）：失效进行中的请求并复位详情与加载态，避免调用接口。
    requestSeq += 1;
    detail.value = null;
    loading.value = false;
    return;
  }
  const seq = ++requestSeq;
  loading.value = true;
  try {
    const res = await clientApi.invoiceDetail(validId);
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
  invoiceId,
  (id) => {
    activeTab.value = 'basic';
    requestSeq += 1; // 失效进行中的旧请求，避免其晚返回覆盖当前路由
    detail.value = null;
    if (id > 0) {
      void loadInvoice(id);
    } else {
      loading.value = false;
    }
  },
  { immediate: true },
);
</script>
<style scoped lang="less">
@import '../finance-detail.less';

.mobile-lines dl {
  display: grid;
  grid-template-columns: 32% minmax(0, 1fr);
  gap: 10px;
  margin: 0;
  font-size: 14px;
  line-height: 22px;

  + dl {
    margin-top: 16px;
    padding-top: 16px;
    border-top: 1px solid var(--color-border-2);
  }
  dt {
    color: var(--color-text-2);
  }
  dd {
    margin: 0;
    text-align: end;
    font-variant-numeric: tabular-nums;
  }
}

/* 占位提示用次级文字色（main 对比度修正；共享 finance-detail.less 不在本次改写范围） */
.related-empty {
  color: var(--color-text-2);
}
</style>
