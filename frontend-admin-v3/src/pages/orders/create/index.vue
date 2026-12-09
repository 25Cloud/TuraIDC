<template>
  <div class="admin-order-create-page">
    <t-card :bordered="false">
      <div class="create-steps">
        <t-steps :current="currentStep" layout="horizontal">
          <t-step-item :title="$t('orders.create.stepCustomer')" />
          <t-step-item :title="$t('orders.create.stepProduct')" />
          <t-step-item :title="$t('orders.create.stepConfirm')" />
        </t-steps>
      </div>
    </t-card>

    <!-- 第一步：选客户 -->
    <t-card v-show="currentStep === 0" :bordered="false" :title="$t('orders.create.stepCustomer')">
      <div class="create-filter">
        <t-input
          v-model="customerKeyword"
          class="filter-keyword"
          clearable
          :placeholder="$t('orders.create.customerSearchPlaceholder')"
          @enter="searchCustomers"
          @clear="searchCustomers"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
      </div>
      <div class="table-scroll">
        <t-table
          row-key="id"
          :data="customers"
          :columns="customerColumns"
          :loading="customerLoading"
          hover
          table-layout="fixed"
          :row-class-name="customerRowClass"
          @row-click="selectCustomer"
        >
          <template #user="{ row }">
            <div class="stack-cell">
              <strong>{{ fieldValue(row.nickname || row.display_name) }}</strong>
              <span>{{ fieldValue(row.email) }}</span>
            </div>
          </template>
          <template #balance="{ row }">{{ formatMoney(row.cash_balance ?? row.balance) }}</template>
        </t-table>
      </div>
      <div v-if="customerTotal > 0" class="pagination-row">
        <t-pagination
          :current="customerPagination.page"
          :page-size="customerPagination.page_size"
          :total="customerTotal"
          :page-size-options="[20, 50]"
          show-jumper
          @change="handleCustomerPageChange"
        />
      </div>
    </t-card>

    <!-- 第二步：选商品 + 配置 -->
    <t-card v-show="currentStep === 1" :bordered="false" :title="$t('orders.create.stepProduct')">
      <div class="selected-customer">
        <span>{{ $t('orders.create.selectedCustomer') }}</span>
        <strong>{{ selectedCustomerLabel }}</strong>
        <t-button variant="text" theme="primary" size="small" @click="currentStep = 0">
          {{ $t('orders.create.changeCustomer') }}
        </t-button>
      </div>

      <div class="create-filter">
        <t-input
          v-model="productKeyword"
          class="filter-keyword"
          clearable
          :placeholder="$t('orders.create.productSearchPlaceholder')"
          @enter="searchProducts"
          @clear="searchProducts"
        >
          <template #suffix-icon><search-icon /></template>
        </t-input>
        <t-select v-model="productCycle" class="filter-cycle" @change="handleCycleChange">
          <t-option v-for="item in cycleOptions" :key="item.value" :label="item.label" :value="item.value" />
        </t-select>
      </div>

      <div class="table-scroll">
        <t-table
          row-key="id"
          :data="products"
          :columns="productColumns"
          :loading="productLoading"
          hover
          table-layout="fixed"
          :row-class-name="productRowClass"
          @row-click="selectProduct"
        >
          <template #productName="{ row }">
            <div class="stack-cell">
              <strong>{{ fieldValue(row.display_name || row.product_spec_display) }}</strong>
              <span>{{ fieldValue(row.category_full_name || row.product_type_label) }}</span>
            </div>
          </template>
          <template #price="{ row }">{{ formatMoney(row.primary_price?.amount) }}</template>
        </t-table>
      </div>
      <div v-if="productTotal > 0" class="pagination-row">
        <t-pagination
          :current="productPagination.page"
          :page-size="productPagination.page_size"
          :total="productTotal"
          :page-size-options="[20, 50]"
          show-jumper
          @change="handleProductPageChange"
        />
      </div>

      <!-- 选中商品后的配置区 -->
      <div v-if="selectedProduct" class="config-section">
        <h4>{{ $t('orders.create.configTitle', { product: selectedProductLabel }) }}</h4>
        <t-form label-align="top" class="config-form">
          <t-form-item
            v-for="option in configOptions"
            :key="option.key"
            :label="option.label"
            :help="option.description"
          >
            <t-select
              v-if="option.type === 'select'"
              v-model="configValues[option.key]"
              :placeholder="$t('orders.create.configPlaceholder')"
              clearable
              @change="refreshQuote"
            >
              <t-option
                v-for="choice in option.choices"
                :key="String(choice.value)"
                :label="choice.label"
                :value="choice.value"
              />
            </t-select>
            <t-input-number
              v-else-if="option.type === 'number'"
              v-model="configValues[option.key] as number"
              :min="option.min ?? 1"
              :max="option.max ?? 9999"
              @change="refreshQuote"
            />
            <t-switch
              v-else-if="option.type === 'switch'"
              v-model="configValues[option.key] as boolean"
              @change="refreshQuote"
            />
            <t-input v-else v-model="configValues[option.key] as string" @blur="refreshQuote" />
          </t-form-item>
        </t-form>
        <t-alert v-if="!configOptions.length" theme="info" :message="$t('orders.create.noConfig')" />

        <div class="quote-panel">
          <t-button theme="primary" variant="outline" :loading="quoteLoading" @click="refreshQuote">
            {{ $t('orders.create.calcPrice') }}
          </t-button>
          <div v-if="quote" class="quote-result">
            <div>
              <span>{{ $t('orders.create.baseAmount') }}</span>
              <strong>{{ formatMoney(quote.base_amount) }}</strong>
            </div>
            <div>
              <span>{{ $t('orders.create.configAmount') }}</span>
              <strong>{{ formatMoney(quote.config_amount) }}</strong>
            </div>
            <div v-if="Number(quote.discount_amount ?? 0) > 0">
              <span>{{ $t('orders.create.discountAmount') }}</span>
              <strong class="is-discount">-{{ formatMoney(quote.discount_amount) }}</strong>
            </div>
            <div class="is-total">
              <span>{{ $t('orders.create.totalAmount') }}</span>
              <strong>{{ formatMoney(quote.total_amount) }}</strong>
            </div>
          </div>
        </div>

        <div class="create-actions">
          <t-button theme="default" variant="outline" @click="currentStep = 0">{{ $t('orders.create.back') }}</t-button>
          <t-button theme="primary" :disabled="!quote?.quote_token" @click="currentStep = 2">
            {{ $t('orders.create.next') }}
          </t-button>
        </div>
      </div>
    </t-card>

    <!-- 第三步：确认下单 -->
    <t-card v-show="currentStep === 2" :bordered="false" :title="$t('orders.create.stepConfirm')">
      <div class="confirm-grid">
        <div>
          <span>{{ $t('orders.create.selectedCustomer') }}</span>
          <strong>{{ selectedCustomerLabel }}</strong>
        </div>
        <div>
          <span>{{ $t('orders.create.selectedProduct') }}</span>
          <strong>{{ selectedProductLabel }}</strong>
        </div>
        <div>
          <span>{{ $t('orders.create.billingCycle') }}</span>
          <strong>{{ cycleLabel(productCycle) }}</strong>
        </div>
        <div>
          <span>{{ $t('orders.create.totalAmount') }}</span>
          <strong class="is-total">{{ formatMoney(quote?.total_amount) }}</strong>
        </div>
      </div>

      <t-form label-align="top" class="confirm-form">
        <t-form-item :label="$t('orders.create.settleMode')" :help="$t('orders.create.settleModeHelp')">
          <t-radio-group v-model="settleMode">
            <t-radio value="invoice">{{ $t('orders.create.settleInvoice') }}</t-radio>
            <t-radio value="paid">{{ $t('orders.create.settlePaid') }}</t-radio>
          </t-radio-group>
        </t-form-item>
        <t-form-item :label="$t('orders.create.remark')">
          <t-input v-model="remark" :placeholder="$t('orders.create.remarkPlaceholder')" />
        </t-form-item>
      </t-form>

      <div class="create-actions">
        <t-button theme="default" variant="outline" @click="currentStep = 1">{{ $t('orders.create.back') }}</t-button>
        <t-button theme="primary" :loading="submitLoading" @click="submitOrder">
          {{ $t('orders.create.submit') }}
        </t-button>
      </div>
    </t-card>
  </div>
</template>
<script setup lang="ts">
import './index.less';

import { SearchIcon } from 'tdesign-icons-vue-next';
import type { PrimaryTableCol, TableRowData } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import { adminApi } from '@/api/admin';
import type { ProductV2SummaryRecord } from '@/api/product';
import { productApi } from '@/api/product';
import { userApi } from '@/api/user';
import { t } from '@/locales';
import { fieldValue, formatMoney } from '@/utils/format';
import { goOrder } from '@/utils/route/adminEntityLink';
import { errorMessage } from '@/utils/userMessage';

defineOptions({ name: 'AdminOrderCreate' });

interface CustomerRow {
  id: number;
  nickname?: string;
  display_name?: string;
  email?: string;
  cash_balance?: number | string;
  balance?: number | string;
  [key: string]: unknown;
}

interface ConfigChoice {
  label: string;
  value: string | number;
}

interface ConfigOption {
  key: string;
  label: string;
  type: 'select' | 'number' | 'switch' | 'text';
  description?: string;
  choices: ConfigChoice[];
  min?: number;
  max?: number;
}

const router = useRouter();
const currentStep = ref(0);
const submitLoading = ref(false);

const customerKeyword = ref('');
const customers = ref<CustomerRow[]>([]);
const customerTotal = ref(0);
const customerLoading = ref(false);
const customerPagination = reactive({ page: 1, page_size: 20 });
const selectedCustomer = ref<CustomerRow | null>(null);

const productKeyword = ref('');
const products = ref<ProductV2SummaryRecord[]>([]);
const productTotal = ref(0);
const productLoading = ref(false);
const productPagination = reactive({ page: 1, page_size: 20 });
const selectedProduct = ref<ProductV2SummaryRecord | null>(null);
const productDetail = ref<Record<string, unknown> | null>(null);

const productCycle = ref('monthly');
const configValues = reactive<Record<string, unknown>>({});
const quote = ref<Record<string, unknown> | null>(null);
const quoteLoading = ref(false);

const settleMode = ref<'invoice' | 'paid'>('invoice');
const remark = ref('');

const cycleOptions = [
  { value: 'monthly', label: t('orders.create.cycleMonthly') },
  { value: 'quarterly', label: t('orders.create.cycleQuarterly') },
  { value: 'semiannually', label: t('orders.create.cycleSemiannual') },
  { value: 'annually', label: t('orders.create.cycleAnnual') },
];

const customerColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'user', title: t('orders.create.customer'), minWidth: 260 },
  { colKey: 'balance', title: t('orders.create.balance'), width: 140 },
];

const productColumns: PrimaryTableCol<TableRowData>[] = [
  { colKey: 'productName', title: t('orders.create.product'), minWidth: 280 },
  { colKey: 'price', title: t('orders.create.monthlyPrice'), width: 150 },
];

const selectedCustomerLabel = computed(() => {
  const row = selectedCustomer.value;
  if (!row) return '';
  return `${fieldValue(row.nickname || row.display_name)} · ${fieldValue(row.email)}`;
});

const selectedProductLabel = computed(() => {
  const row = selectedProduct.value;
  if (!row) return '';
  return fieldValue(row.display_name || row.product_spec_display);
});

/**
 * 把后台商品详情里的 `config_options` 归一化成可渲染的配置项。
 *
 * 商品配置项在库里的形状随商品来源不同（自建 / 上游同步），这里只认三件事：
 * 有 key、有可选值、能判断出控件类型；认不出的降级为文本输入，不让整页渲染失败。
 */
const configOptions = computed<ConfigOption[]>(() => {
  const raw = productDetail.value?.config_options;
  if (!Array.isArray(raw)) return [];

  return raw
    .map((item, index): ConfigOption | null => {
      if (!item || typeof item !== 'object') return null;
      const record = item as Record<string, unknown>;
      const key = String(record.key || record.name || record.field || `option_${index}`);
      const label = String(record.label || record.title || record.name || key);
      const rawChoices = record.options ?? record.choices ?? record.values;
      const choices: ConfigChoice[] = Array.isArray(rawChoices)
        ? rawChoices.map((choice) => {
            if (choice && typeof choice === 'object') {
              const c = choice as Record<string, unknown>;
              return {
                label: String(c.label ?? c.name ?? c.value ?? ''),
                value: (c.value ?? c.id ?? c.label ?? '') as string | number,
              };
            }
            return { label: String(choice ?? ''), value: String(choice ?? '') };
          })
        : [];

      let type: ConfigOption['type'] = 'text';
      if (choices.length > 0) type = 'select';
      else if (record.type === 'number' || record.type === 'range') type = 'number';
      else if (record.type === 'switch' || record.type === 'boolean' || record.type === 'checkbox') type = 'switch';

      return {
        key,
        label,
        type,
        description: record.description ? String(record.description) : undefined,
        choices,
        min: typeof record.min === 'number' ? record.min : undefined,
        max: typeof record.max === 'number' ? record.max : undefined,
      };
    })
    .filter((item): item is ConfigOption => item !== null);
});

function customerRowClass({ row }: { row: CustomerRow }) {
  return selectedCustomer.value?.id === row.id ? 'is-selected-row' : '';
}

function productRowClass({ row }: { row: ProductV2SummaryRecord }) {
  return selectedProduct.value?.id === row.id ? 'is-selected-row' : '';
}

async function searchCustomers() {
  customerLoading.value = true;
  try {
    const response = await userApi.list({
      keyword: customerKeyword.value || undefined,
      page: customerPagination.page,
      page_size: customerPagination.page_size,
    });
    customers.value = (response.list || []) as CustomerRow[];
    customerTotal.value = Number(response.total || 0);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('orders.create.loadCustomersFailed')));
  } finally {
    customerLoading.value = false;
  }
}

function handleCustomerPageChange(data: { current: number; pageSize: number }) {
  customerPagination.page = data.current;
  customerPagination.page_size = data.pageSize;
  searchCustomers();
}

function selectCustomer({ row }: { row: TableRowData }) {
  const customer = row as unknown as CustomerRow;
  selectedCustomer.value = customer;
  currentStep.value = 1;
  if (!products.value.length) searchProducts();
}

async function searchProducts() {
  productLoading.value = true;
  try {
    const response = await productApi.list({
      keyword: productKeyword.value || undefined,
      status: 1,
      page: productPagination.page,
      page_size: productPagination.page_size,
    });
    products.value = (response.list || []) as unknown as ProductV2SummaryRecord[];
    productTotal.value = Number(response.total || 0);
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('orders.create.loadProductsFailed')));
  } finally {
    productLoading.value = false;
  }
}

function handleProductPageChange(data: { current: number; pageSize: number }) {
  productPagination.page = data.current;
  productPagination.page_size = data.pageSize;
  searchProducts();
}

async function selectProduct({ row }: { row: TableRowData }) {
  const product = row as unknown as ProductV2SummaryRecord;
  selectedProduct.value = product;
  quote.value = null;
  Object.keys(configValues).forEach((key) => delete configValues[key]);

  try {
    const detail = await productApi.detail(product.id);
    productDetail.value = detail as unknown as Record<string, unknown>;
    // 有默认值的配置项先填上，减少管理员手点
    for (const option of configOptions.value) {
      const raw = (detail as unknown as Record<string, unknown>).config_options;
      if (Array.isArray(raw)) {
        const match = raw.find((item) => {
          const record = item as Record<string, unknown>;
          return String(record?.key || record?.name || record?.field || '') === option.key;
        }) as Record<string, unknown> | undefined;
        if (match && match.default !== undefined) configValues[option.key] = match.default;
      }
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('orders.create.loadProductFailed')));
  }
}

function handleCycleChange() {
  quote.value = null;
}

async function refreshQuote() {
  if (!selectedCustomer.value || !selectedProduct.value) return;
  quoteLoading.value = true;
  try {
    quote.value = await adminApi.adminOrders.quote({
      user_id: selectedCustomer.value.id,
      product_id: Number(selectedProduct.value.id),
      billing_cycle: productCycle.value,
      quantity: 1,
      config: { ...configValues },
    });
  } catch (error) {
    quote.value = null;
    MessagePlugin.error(errorMessage(error, t('orders.create.quoteFailed')));
  } finally {
    quoteLoading.value = false;
  }
}

async function submitOrder() {
  if (!selectedCustomer.value || !selectedProduct.value || !quote.value?.quote_token) return;

  submitLoading.value = true;
  try {
    const result = await adminApi.adminOrders.store({
      user_id: selectedCustomer.value.id,
      product_id: Number(selectedProduct.value.id),
      billing_cycle: productCycle.value,
      quantity: 1,
      config: { ...configValues },
      quote_token: String(quote.value.quote_token),
      settle: settleMode.value,
      remark: remark.value || undefined,
    });

    MessagePlugin.success(result.settled ? t('orders.create.createdAndPaid') : t('orders.create.created'));

    const invoice = (result.invoice || {}) as Record<string, unknown>;
    const orderId = invoice.order_id;
    if (orderId) {
      goOrder(router, orderId);
    } else {
      resetAll();
    }
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('orders.create.createFailed')));
  } finally {
    submitLoading.value = false;
  }
}

function resetAll() {
  currentStep.value = 0;
  selectedCustomer.value = null;
  selectedProduct.value = null;
  productDetail.value = null;
  quote.value = null;
  remark.value = '';
  settleMode.value = 'invoice';
}

// 配置项或周期一变就让上次报价失效：否则管理员改了带宽却还能拿着旧价点下一步。
watch(
  () => [productCycle.value, JSON.stringify(configValues)] as const,
  () => {
    quote.value = null;
  },
);

function cycleLabel(value: string) {
  return cycleOptions.find((item) => item.value === value)?.label || value;
}

onMounted(() => searchCustomers());
</script>
