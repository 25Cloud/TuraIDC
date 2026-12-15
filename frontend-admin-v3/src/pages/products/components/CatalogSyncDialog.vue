<template>
  <t-dialog
    v-model:visible="visibleProxy"
    :header="$t('products.catalogSync.title')"
    width="520px"
    :confirm-btn="{ content: $t('products.catalogSync.confirm'), loading: submitting }"
    @confirm="submit"
  >
    <p class="catalog-sync-target">
      {{ $t('products.catalogSync.target') }}
      <strong>{{ scopeLabel }}</strong>
    </p>
    <p v-if="productCount > 0" class="catalog-sync-target">
      {{ $t('products.catalogSync.productCount', { count: productCount }) }}
    </p>

    <t-checkbox-group v-model="selected" class="catalog-sync-options">
      <t-checkbox value="description" :label="$t('products.catalogSync.description')" />
      <t-checkbox value="price" :label="$t('products.catalogSync.price')" />
      <t-checkbox value="config" :label="$t('products.catalogSync.config')" />
      <t-checkbox value="trial" :label="$t('products.catalogSync.trial')" />
    </t-checkbox-group>
    <p class="catalog-sync-hint">{{ $t('products.catalogSync.priceHint') }}</p>
  </t-dialog>
</template>
<script setup lang="ts">
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, ref, watch } from 'vue';

import { productApi } from '@/api/product';
import { t } from '@/locales';

import { errorMessage } from '../composables/useProductShared';

/**
 * 商品目录「同步上游」弹窗。
 *
 * 三个作用域共用一个组件（scope 由调用方按菜单入口决定，直接用后端的
 * scope_type 取值）：
 *   - product：单个商品（商品行的三个点菜单）；
 *   - third_group / second_group：分组行的三个点 / 右键菜单，同步其下全部商品。
 *
 * 复选默认全选；「同步价格」= 商品价格 + 配置项价格（后端两个开关一起开），
 * 「同步配置」只拉配置项结构。
 */
const props = defineProps<{
  visible: boolean;
  scope: 'product' | 'third_group' | 'second_group' | 'products';
  /** products 批量 scope：勾选的商品集合（scope_id 不适用） */
  productIds?: number[];
  scopeId: number;
  scopeLabel: string;
  productCount?: number;
}>();

const emit = defineEmits<{
  (event: 'update:visible', value: boolean): void;
  (event: 'success'): void;
}>();

const visibleProxy = computed({
  get: () => props.visible,
  set: (value: boolean) => emit('update:visible', value),
});

// 默认全选：每次打开弹窗都重置为全选态
const selected = ref<string[]>(['description', 'price', 'config', 'trial']);
const submitting = ref(false);

watch(
  () => props.visible,
  (visible) => {
    if (!visible) return;
    submitting.value = false;
    selected.value = ['description', 'price', 'config', 'trial'];
  },
);

async function submit() {
  if (!selected.value.length) {
    MessagePlugin.warning(t('products.catalogSync.selectOne'));
    return;
  }

  submitting.value = true;
  try {
    const response = await productApi.catalogSync({
      scope_type: props.scope,
      scope_id: props.scopeId,
      // products 批量 scope：按勾选的商品集合同步，不带 scope_id
      ...(props.scope === 'products' ? { product_ids: props.productIds || [] } : {}),
      sync_description: selected.value.includes('description'),
      // 「同步价格」同时覆盖商品价格与配置项价格
      sync_pricing: selected.value.includes('price'),
      sync_config_pricing: selected.value.includes('price'),
      sync_config_options: selected.value.includes('config'),
      // 「同步试用」：开关/时长/单位/试用价/每人台数/资格条件随上游更新
      sync_trial: selected.value.includes('trial'),
    });

    notifyResult(response);
    emit('update:visible', false);
    emit('success');
  } catch (error) {
    MessagePlugin.error(errorMessage(error, t('products.catalogSync.failed')));
  } finally {
    submitting.value = false;
  }
}

interface CatalogSyncResponse {
  product_count?: number;
  pricing_config?: {
    synced_count?: number;
    skipped_count?: number;
    items?: Array<{ status?: string; product_name?: string; reason?: string }>;
  };
  description?: {
    summary?: { total?: number; synced?: number; changed?: number; skipped?: number; failed?: number };
  };
}

/**
 * 结果提示必须反映真实情况：全部跳过 / 上游失败时不能弹成功。
 * 价格与配置是逐商品结果（skipped 带原因），描述是 summary 口径。
 */
function notifyResult(response: CatalogSyncResponse) {
  const parts: string[] = [];
  let hasSuccess = false;

  const pricing = response.pricing_config;
  if (pricing) {
    const synced = Number(pricing.synced_count ?? 0);
    const skipped = Number(pricing.skipped_count ?? 0);
    if (synced > 0) hasSuccess = true;
    parts.push(t('products.catalogSync.pricingResult', { synced, skipped }));

    const reasons = (pricing.items || [])
      .filter((item) => item.status === 'skipped' && item.reason)
      .slice(0, 3)
      .map((item) => `${item.product_name}：${item.reason}`);
    if (reasons.length) {
      parts.push(reasons.join('；'));
    }
  }

  const description = response.description?.summary;
  if (description) {
    const changed = Number(description.changed ?? 0);
    const synced = Number(description.synced ?? 0);
    if (changed > 0 || synced > 0) hasSuccess = true;
    parts.push(
      t('products.catalogSync.descriptionResult', {
        changed,
        skipped: Number(description.skipped ?? 0),
        failed: Number(description.failed ?? 0),
      }),
    );
  }

  const message = parts.join('；');
  if (!hasSuccess) {
    MessagePlugin.warning(message || t('products.catalogSync.failed'));
  } else {
    MessagePlugin.success(message);
  }
}
</script>
<style scoped lang="scss">
.catalog-sync-target {
  margin: 0 0 4px;
  color: var(--td-text-color-primary);
  font-size: 14px;

  strong {
    font-weight: 600;
  }
}

.catalog-sync-options {
  display: flex;
  flex-direction: column;
  gap: 10px;
  margin: 12px 0 4px;
}

.catalog-sync-hint {
  margin: 0;
  color: var(--td-text-color-placeholder);
  font-size: 12px;
}
</style>
