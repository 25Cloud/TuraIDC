<template>
  <t-dialog
    :visible="visible"
    :header="$t('services.productDialog.title')"
    width="720px"
    top="8vh"
    :confirm-btn="{
      content: $t('services.productDialog.confirm'),
      theme: 'primary',
      loading: submitting,
    }"
    :cancel-btn="$t('common.cancel')"
    @update:visible="handleVisibleChange"
    @cancel="handleCancel"
    @confirm="submit"
  >
    <div class="service-product-dialog">
      <!-- 风险口径放最上面：这是本地改绑，不会替运营去上游改规格 -->
      <t-alert theme="warning" :message="$t('services.productDialog.riskNotice')" />

      <section class="product-section">
        <h4>{{ $t('services.productDialog.sectionCurrent') }}</h4>
        <dl class="product-info-grid">
          <div class="product-info-item">
            <dt>{{ $t('services.productDialog.instanceLabel') }}</dt>
            <dd>
              {{ instanceDisplayName }}
              <span class="product-info-id">#{{ serviceId }}</span>
            </dd>
          </div>
          <div class="product-info-item">
            <dt>{{ $t('services.productDialog.currentProduct') }}</dt>
            <dd>#{{ currentProductId }} {{ currentProductName }}</dd>
          </div>
          <div class="product-info-item">
            <dt>{{ $t('services.productDialog.groupLabel') }}</dt>
            <dd>{{ groupText }}</dd>
          </div>
          <div class="product-info-item">
            <dt>{{ $t('services.productDialog.billingCycleLabel') }}</dt>
            <dd>{{ billingCycleText }}</dd>
          </div>
          <div class="product-info-item">
            <dt>{{ $t('services.productDialog.currentAmountLabel') }}</dt>
            <dd>{{ amountText }}</dd>
          </div>
        </dl>
      </section>

      <section class="product-section">
        <h4>{{ $t('services.productDialog.sectionTarget') }}</h4>

        <div v-if="loadError" class="product-load-error">
          <t-alert theme="error" :message="loadError" />
          <t-button size="small" theme="default" :loading="loading" @click="loadProducts()">
            {{ $t('services.productDialog.retry') }}
          </t-button>
        </div>

        <t-loading :loading="loading" size="small">
          <p v-if="loading" class="product-loading-text">{{ $t('services.productDialog.loading') }}</p>
          <template v-else-if="!loadError">
            <t-empty v-if="!groupId" :description="$t('services.productDialog.noGroup')" />
            <t-empty v-else-if="!candidates.length" :description="$t('services.productDialog.empty')" />
            <t-form v-else :data="form" label-align="top" class="product-form">
              <t-form-item :label="$t('services.productDialog.targetLabel')">
                <t-select
                  v-model="form.product_id"
                  filterable
                  clearable
                  :placeholder="$t('services.productDialog.targetPlaceholder')"
                >
                  <t-option v-for="item in candidates" :key="item.id" :value="item.id" :label="optionLabel(item)" />
                </t-select>
                <p class="product-hint">{{ $t('services.productDialog.targetHint') }}</p>
              </t-form-item>

              <div v-if="selectedCandidate" class="product-compare">
                <p class="product-compare-line">{{ monthlyCompareText }}</p>
                <p class="product-compare-line">{{ cycleCompareText }}</p>
                <p class="product-hint">{{ $t('services.productDialog.compareHint') }}</p>
                <t-alert
                  v-if="form.sync_renew_pricing && targetCycleMissing"
                  theme="warning"
                  class="product-compare-warning"
                  :message="$t('services.productDialog.cyclePriceMissing', { cycle: billingCycleText })"
                />
              </div>

              <div class="product-sync">
                <t-checkbox v-model="form.sync_renew_pricing">{{ $t('services.productDialog.syncLabel') }}</t-checkbox>
                <p class="product-hint product-sync-hint">
                  {{
                    form.sync_renew_pricing
                      ? $t('services.productDialog.syncHintOn')
                      : $t('services.productDialog.syncHintOff')
                  }}
                </p>
              </div>

              <t-form-item :label="$t('services.productDialog.reasonLabel')">
                <t-textarea
                  v-model="form.reason"
                  :maxlength="200"
                  :autosize="{ minRows: 2, maxRows: 4 }"
                  :placeholder="$t('services.productDialog.reasonPlaceholder')"
                />
              </t-form-item>

              <t-checkbox v-model="form.upstream_confirmed">{{
                $t('services.productDialog.upstreamConfirm')
              }}</t-checkbox>
            </t-form>
          </template>
        </t-loading>
      </section>
    </div>
  </t-dialog>
</template>
<script setup lang="ts">
import { billingCycleLabel as billingCycleLabelOf, normalizeBillingCycle } from '@shared/billingCycle';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';

import type { ProductRecord } from '@/api/product';
import { productApi } from '@/api/product';
import type { ServiceProductChangePayload } from '@/api/user';
import { userApi } from '@/api/user';
import { t } from '@/locales';
import { formatMoney } from '@/utils/format';
import { errorMessage } from '@/utils/userMessage';

/**
 * 管理端「修改商品」对话框：把实例改绑到同分组的另一个商品（本地操作）。
 *
 * 数据口径：
 * 1) 实例详情 `product.id` 是当前商品；同分组严格按 `products.product_group_id`
 *    （三级分组 id，对应商品详情 classification.third_product_group_id）判定，
 *    由 `productApi.detail` 取当前商品分组，再按 `third_product_group_id` 拉同组列表；
 * 2) 管理端商品列表摘要不含 pay_type / 完整 pricing，同组候选通常 <20 个，
 *    所以只对同组、启用、未删除、非当前商品的候选并行取 `productApi.detail`，
 *    再按 pay_type=recurring 过滤并取各周期价格；
 * 3) 续费价的实际折算由后端 buildDefaultRenewPricing 负责，这里只展示当前周期
 *    标价对比，不自行推算其它周期的新价格，避免与后端口径不一致。
 */

interface ServiceSnapshot {
  id?: number | string;
  name?: string;
  custom_service_name?: string;
  product_display_name?: string;
  domain?: string;
  billing_cycle?: string;
  billing_cycle_label?: string;
  amount?: number | string;
  product?: {
    id?: number | string;
    name?: string;
    display_name?: string;
  } | null;
  product_id?: number | string;
}

interface ProductCandidate {
  id: number;
  name: string;
  monthlyPrice: number | null;
  pricing: Record<string, number | string>;
}

const props = withDefaults(
  defineProps<{
    visible?: boolean;
    userId: string;
    serviceId: number;
    /** 当前实例详情快照（用于展示实例名/当前商品/周期/金额） */
    service?: ServiceSnapshot | null;
  }>(),
  { visible: false, service: null },
);

const emit = defineEmits<{
  (event: 'update:visible', value: boolean): void;
  (event: 'success', payload: Record<string, unknown>): void;
}>();

/** 后端 ProductPayType::normalize 会把空值/未知值回落 recurring，前端过滤保持同一口径 */
const NON_RECURRING_PAY_TYPES = new Set(['free', 'onetime', 'day', 'hour']);

function isRecurringPayType(value: unknown): boolean {
  return !NON_RECURRING_PAY_TYPES.has(
    String(value ?? '')
      .trim()
      .toLowerCase(),
  );
}

function toPrice(value: unknown): number | null {
  if (value === undefined || value === null || value === '') return null;
  const numeric = Number(value);
  return Number.isFinite(numeric) ? numeric : null;
}

function createForm() {
  return {
    product_id: undefined as number | undefined,
    sync_renew_pricing: true,
    reason: '',
    upstream_confirmed: false,
  };
}

const form = reactive(createForm());
const submitting = ref(false);
const loading = ref(false);
const loadError = ref('');
const currentProduct = ref<ProductRecord | null>(null);
const candidates = ref<ProductCandidate[]>([]);
const groupId = ref(0);
const groupName = ref('');

/** 仅接受最近一次加载的结果，避免关闭/重开后旧请求回写 */
let loadToken = 0;

const currentProductId = computed(() => {
  const fromProduct = Number(props.service?.product?.id || 0);
  if (Number.isFinite(fromProduct) && fromProduct > 0) return fromProduct;
  const fallback = Number(props.service?.product_id || 0);
  return Number.isFinite(fallback) && fallback > 0 ? fallback : 0;
});

const instanceDisplayName = computed(() => {
  const name = String(
    props.service?.custom_service_name || props.service?.name || props.service?.product_display_name || '',
  ).trim();
  return name || t('services.console.serviceLabel', { id: props.serviceId });
});

const currentProductName = computed(() => {
  const fromDetail = String(currentProduct.value?.display_name || currentProduct.value?.name || '').trim();
  if (fromDetail) return fromDetail;
  return (
    String(
      props.service?.product?.display_name || props.service?.product?.name || props.service?.product_display_name || '',
    ).trim() || t('services.productDialog.unknownProduct')
  );
});

const billingCycleText = computed(() => {
  const label = String(props.service?.billing_cycle_label || '').trim();
  if (label) return label;
  const cycle = String(props.service?.billing_cycle || '').trim();
  return cycle ? billingCycleLabelOf(cycle) || cycle : '-';
});

const amountText = computed(() => formatMoney(props.service?.amount));

const groupText = computed(() => {
  if (!currentProduct.value) return '-';
  if (groupId.value <= 0) return t('services.productDialog.ungrouped');
  const name = groupName.value || String(currentProduct.value.third_product_group_name || '').trim();
  return name ? `${name}（#${groupId.value}）` : `#${groupId.value}`;
});

const selectedCandidate = computed(() => candidates.value.find((item) => item.id === Number(form.product_id)) || null);

const currentMonthlyPrice = computed(() => toPrice(currentProduct.value?.pricing?.monthly));
const targetMonthlyPrice = computed(() => selectedCandidate.value?.monthlyPrice ?? null);
const targetCyclePrice = computed(() => {
  // 与后端 BillingCycle::normalize 对齐：yearly / biannually 等历史别名也能取到目标商品标价
  const cycle = normalizeBillingCycle(props.service?.billing_cycle);
  if (!cycle || !selectedCandidate.value) return null;
  return toPrice(selectedCandidate.value.pricing?.[cycle]);
});

/** 开启同步续费价时，目标商品必须给当前计费周期配了正价，否则后端会拒绝；提前在弹窗里说明 */
const targetCycleMissing = computed(
  () => targetCyclePrice.value === null || !Number.isFinite(targetCyclePrice.value) || targetCyclePrice.value <= 0,
);

function formatOptionalMoney(value: number | null): string {
  return value === null ? t('services.console.notConfigured') : formatMoney(value);
}

const monthlyCompareText = computed(() =>
  t('services.productDialog.compareMonthly', {
    current: formatOptionalMoney(currentMonthlyPrice.value),
    target: formatOptionalMoney(targetMonthlyPrice.value),
  }),
);

const cycleCompareText = computed(() =>
  t('services.productDialog.compareCycle', {
    cycle: billingCycleText.value,
    current: formatMoney(props.service?.amount),
    target: formatOptionalMoney(targetCyclePrice.value),
  }),
);

function optionLabel(item: ProductCandidate): string {
  return t('services.productDialog.optionLabel', {
    id: item.id,
    name: item.name,
    price: formatOptionalMoney(item.monthlyPrice),
  });
}

function resolveGroupName(product: ProductRecord): string {
  const fullName = String(product.effective_product_group_full_name || '').trim();
  if (fullName) return fullName;
  return [product.first_product_group_name, product.second_product_group_name, product.third_product_group_name]
    .map((value) => String(value || '').trim())
    .filter(Boolean)
    .join(' / ');
}

function resolveCandidateGroupId(product: ProductRecord): number {
  const thirdId = Number(product.third_product_group_id || 0);
  if (thirdId > 0) return thirdId;
  // 正常接口一定会带 third_product_group_id；这里只对旧字段/兜底数据放宽到 effective id
  return Number(product.effective_product_group_id || 0);
}

function isListedCandidate(product: ProductRecord, currentId: number): boolean {
  const id = Number(product.id || 0);
  if (!Number.isFinite(id) || id <= 0 || id === currentId) return false;
  if (resolveCandidateGroupId(product) !== groupId.value) return false;
  if (Number(product.status) !== 1) return false;
  if (product.is_deleted || String(product.lifecycle_status || 'active') === 'deleted') return false;
  return true;
}

/** 详情拿到后的最终过滤：同组、启用、未删除、周期订阅、非当前商品 */
function isEligibleCandidate(product: ProductRecord, currentId: number): boolean {
  const id = Number(product.id || 0);
  if (!Number.isFinite(id) || id <= 0 || id === currentId) return false;
  if (resolveCandidateGroupId(product) !== groupId.value) return false;
  if (Number(product.status) !== 1) return false;
  if (product.is_deleted || String(product.lifecycle_status || 'active') === 'deleted') return false;
  return isRecurringPayType(product.pay_type);
}

function toCandidate(product: ProductRecord): ProductCandidate {
  const id = Number(product.id);
  const pricing =
    product.pricing && typeof product.pricing === 'object' ? (product.pricing as Record<string, number | string>) : {};
  return {
    id,
    name: String(product.display_name || product.name || `#${id}`).trim() || `#${id}`,
    monthlyPrice: toPrice(pricing.monthly),
    pricing,
  };
}

async function loadGroupProducts(gid: number, token: number): Promise<ProductRecord[]> {
  const collected: ProductRecord[] = [];
  const pageSize = 100;
  // 列表接口 page_size 上限 100；同分组通常不足 20 个，这里仍翻页取全，最多 20 页防御异常
  for (let page = 1; page <= 20; page += 1) {
    const response = await productApi.list({
      third_product_group_id: gid,
      status: 1,
      lifecycle_status: 'active',
      page,
      page_size: pageSize,
    });
    if (token !== loadToken) return collected;
    const batch = Array.isArray(response.list) ? response.list : [];
    collected.push(...batch);
    const total = Number(response.total || 0);
    if (batch.length === 0) break;
    if (total > 0 ? collected.length >= total : batch.length < pageSize) break;
    if (batch.length < pageSize) break;
  }
  return collected;
}

async function loadProducts() {
  const token = ++loadToken;
  loading.value = true;
  loadError.value = '';
  candidates.value = [];
  currentProduct.value = null;
  groupId.value = 0;
  groupName.value = '';

  const productId = currentProductId.value;
  if (productId <= 0) {
    loading.value = false;
    loadError.value = t('services.productDialog.missingProduct');
    return;
  }

  try {
    const current = await productApi.detail(productId);
    if (token !== loadToken) return;
    currentProduct.value = current;
    const gid = Number(current.third_product_group_id || 0);
    groupId.value = gid;
    groupName.value = resolveGroupName(current);
    if (gid <= 0) {
      candidates.value = [];
      return;
    }

    const list = await loadGroupProducts(gid, token);
    if (token !== loadToken) return;
    const pool = list.filter((item) => isListedCandidate(item, productId));
    const detailed = await Promise.all(
      pool.map(async (item) => {
        try {
          return await productApi.detail(item.id);
        } catch {
          // 单个候选详情失败时不拖垮整个弹窗，只是无法确认 pay_type/pricing，跳过
          return null;
        }
      }),
    );
    if (token !== loadToken) return;

    const loaded = detailed.filter((item): item is ProductRecord => Boolean(item));
    if (pool.length > 0 && loaded.length === 0) {
      throw new Error(t('services.productDialog.loadFailed'));
    }

    candidates.value = loaded
      .filter((item) => isEligibleCandidate(item, productId))
      .map(toCandidate)
      .sort((a, b) => a.id - b.id);
  } catch (error) {
    if (token !== loadToken) return;
    loadError.value = errorMessage(error, t('services.productDialog.loadFailed'));
  } finally {
    if (token === loadToken) loading.value = false;
  }
}

function resetAndLoad() {
  Object.assign(form, createForm());
  void loadProducts();
}

watch(
  () => props.visible,
  (visible) => {
    if (visible) {
      resetAndLoad();
    } else {
      loadToken += 1;
    }
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  loadToken += 1;
});

function handleCancel() {
  if (submitting.value) return;
  emit('update:visible', false);
}

function handleVisibleChange(value: boolean) {
  if (!value && submitting.value) return;
  emit('update:visible', value);
}

async function submit() {
  if (submitting.value) return;

  const target = selectedCandidate.value;
  if (!target) {
    MessagePlugin.warning(t('services.productDialog.selectRequired'));
    return;
  }
  if (!form.upstream_confirmed) {
    MessagePlugin.warning(t('services.productDialog.upstreamConfirmRequired'));
    return;
  }
  const reason = form.reason.trim();
  if (reason.length > 200) {
    MessagePlugin.warning(t('services.productDialog.reasonTooLong'));
    return;
  }

  const payload: ServiceProductChangePayload = {
    product_id: target.id,
    sync_renew_pricing: form.sync_renew_pricing,
    expected_product_id: currentProductId.value,
  };
  if (reason) payload.reason = reason;

  submitting.value = true;
  try {
    const response = await userApi.changeServiceProduct(props.userId, props.serviceId, payload);
    MessagePlugin.success(t('services.productDialog.success'));
    emit('success', (response || {}) as Record<string, unknown>);
    emit('update:visible', false);
  } catch (error) {
    // 后端的中文错误原样透出（同组校验、409 并发冲突、422 字段校验等）；弹窗保留，可修改后重试
    MessagePlugin.error(errorMessage(error, t('services.productDialog.failed')));
  } finally {
    submitting.value = false;
  }
}
</script>
<style lang="less" scoped>
.service-product-dialog {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-m);
  /* 内容较长：限制内容区高度并内部滚动，保证底部确认按钮在常见视口内始终可见 */
  max-height: min(64vh, 620px);
  padding-right: 2px;
  overflow-y: auto;
}

.product-section {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-s);
}

.product-section h4 {
  position: relative;
  margin: 0;
  padding-left: 10px;
  color: var(--td-text-color-primary);
  font-size: var(--td-font-size-size-3, 14px);
  font-weight: 650;
  line-height: 22px;
}

.product-section h4::before {
  position: absolute;
  inset: 4px auto 4px 0;
  width: 3px;
  border-radius: var(--td-radius-small, 2px);
  background: var(--td-brand-color);
  content: '';
}

.product-info-grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--td-comp-margin-s) var(--td-comp-margin-m);
  margin: 0;
  padding: var(--td-comp-margin-s) var(--td-comp-margin-m);
  border: 1px solid var(--td-component-border);
  border-radius: var(--td-radius-default, 6px);
  background: var(--td-bg-color-container-hover);
}

.product-info-item {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.product-info-item dt {
  color: var(--td-text-color-placeholder);
  font-size: var(--td-font-size-size-1, 12px);
  line-height: 1.4;
}

.product-info-item dd {
  margin: 0;
  color: var(--td-text-color-primary);
  font-size: var(--td-font-size-body-medium, 14px);
  font-weight: 600;
  line-height: 1.5;
  word-break: break-word;
}

.product-info-id {
  margin-left: 4px;
  color: var(--td-text-color-secondary);
  font-weight: 500;
}

.product-form {
  display: flex;
  flex-direction: column;
  gap: var(--td-comp-margin-xs);
}

.product-form :deep(.t-form__item) {
  margin-bottom: var(--td-comp-margin-s);
}

/* 控件与下方说明竖排：t-form 默认把控件内容当行内序列，说明文字会挤到下拉框右侧 */
.product-form :deep(.t-form__controls-content) {
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 2px;
}

.product-form :deep(.t-select) {
  width: 100%;
}

.product-hint {
  margin: 4px 0 0;
  color: var(--td-text-color-placeholder);
  font-size: var(--td-font-size-size-1, 12px);
  line-height: 1.5;
}

.product-load-error {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--td-comp-margin-s);
}

.product-loading-text {
  margin: 0;
  padding: var(--td-comp-margin-m) 0;
  color: var(--td-text-color-secondary);
  font-size: var(--td-font-size-body-small, 13px);
}

.product-compare {
  display: flex;
  flex-direction: column;
  gap: 4px;
  margin-bottom: var(--td-comp-margin-s);
  padding: var(--td-comp-margin-s) var(--td-comp-margin-m);
  border: 1px solid var(--td-component-border);
  border-radius: var(--td-radius-default, 6px);
  background: var(--td-bg-color-container-hover);
}

.product-compare-line {
  margin: 0;
  color: var(--td-text-color-primary);
  font-size: var(--td-font-size-body-small, 13px);
  font-weight: 600;
  line-height: 1.6;
  word-break: break-word;
}

.product-compare-warning {
  margin-top: 4px;
}

.product-sync {
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-bottom: var(--td-comp-margin-s);
}

.product-sync-hint {
  margin-top: 0;
  padding-left: 24px;
}

@media (width <= 640px) {
  .service-product-dialog {
    max-height: 70vh;
  }

  .product-info-grid {
    grid-template-columns: 1fr;
  }
}
</style>
