<template>
  <section class="coupon-page">
    <header class="client-page-heading">
      <h1>{{ $t('client.coupons.title') }}</h1>
    </header>

    <a-card class="coupon-card-shell" :bordered="false">
      <div class="coupon-filter-bar">
        <a-input
          v-model="currentState.keyword"
          :input-attrs="{
            'aria-label':
              activeTab === 'plaza'
                ? $t('client.coupons.searchClaimablePlaceholder')
                : $t('client.coupons.searchNamePlaceholder'),
          }"
          allow-clear
          :placeholder="
            activeTab === 'plaza'
              ? $t('client.coupons.searchClaimablePlaceholder')
              : $t('client.coupons.searchNamePlaceholder')
          "
          @press-enter="handleSearch(activeTab)"
          @clear="handleSearch(activeTab)"
        >
          <template #suffix><search-icon /></template>
        </a-input>
        <a-select
          v-model="currentState.status"
          role="combobox"
          :aria-label="$t('client.coupons.allStatusPlaceholder')"
          allow-clear
          :placeholder="$t('client.coupons.allStatusPlaceholder')"
          @change="handleSearch(activeTab)"
        >
          <a-option
            v-for="item in currentStatusOptions"
            :key="item.value"
            role="option"
            :aria-selected="currentState.status === item.value"
            :label="item.label"
            :value="item.value"
          />
        </a-select>
      </div>
    </a-card>

    <div class="coupon-tabs" role="tablist" :aria-label="$t('client.coupons.categoryAriaLabel')">
      <!-- tablist 的子元素必须是 role="tab"：按钮默认语义是 button，
           axe aria-required-children 会因此判整组标签不可用。 -->
      <a-button
        role="tab"
        :aria-selected="activeTab === 'owned'"
        :type="activeTab === 'owned' ? 'primary' : 'secondary'"
        @click="switchTab('owned')"
        >{{ $t('client.coupons.ownedTab') }}</a-button
      >
      <a-button
        role="tab"
        :aria-selected="activeTab === 'plaza'"
        :type="activeTab === 'plaza' ? 'primary' : 'secondary'"
        @click="switchTab('plaza')"
        >{{ $t('client.coupons.plazaTab') }}</a-button
      >
    </div>

    <template v-if="activeTab === 'owned'">
      <div class="coupon-list-shell">
        <data-state
          :loading-text="$t('shared.state.loading')"
          :empty-text="$t('shared.state.empty')"
          :loading="ownedState.loading"
          :empty="!ownedState.list.length"
          :description="$t('client.coupons.emptyOwned')"
          :error="!!ownedState.error"
          :error-text="$t('common.loadFailed')"
          :error-detail="ownedState.error"
          :retry-text="$t('common.retry')"
          @retry="loadList('owned')"
        >
          <div class="coupon-grid">
            <article v-for="item in ownedState.list" :key="item.id" class="coupon-item">
              <button class="coupon-item__detail" type="button" @click="openCouponDetail(item)">
                {{ $t('client.coupons.detail') }}
              </button>
              <div class="coupon-item__head">
                <div class="coupon-item__value">
                  <span>{{ resolveDiscountTypeLabel(item.discount_type) }}</span>
                  <strong>{{ resolveDiscountValue(item) }}</strong>
                </div>
                <a-tag :color="resolveStatusTheme(item)">
                  {{ item.status_label || item.status || '--' }}
                </a-tag>
              </div>
              <div class="coupon-item__body">
                <strong>{{ item.name || $t('client.coupons.couponNameFallback') }}</strong>
                <p>{{ item.description || item.status_reason || $t('client.coupons.ownedDescriptionFallback') }}</p>
                <div class="coupon-item__chips">
                  <span>{{ resolveThresholdText(item) }}</span>
                  <span>{{ resolveDiscountAmountText(item) }}</span>
                  <span v-if="item.first_order_only">{{ $t('client.coupons.firstOrderOnly') }}</span>
                  <span v-if="item.per_user_limit">{{
                    $t('client.coupons.usableTimes', { used: item.remaining_times ?? 0, total: item.per_user_limit })
                  }}</span>
                  <span v-else>{{ $t('client.coupons.unlimitedTimes') }}</span>
                </div>
              </div>
              <div class="coupon-item__foot">
                <span>{{ item.validity_text || item.expires_at || '--' }}</span>
              </div>
            </article>
          </div>
        </data-state>
      </div>
      <div v-if="ownedState.total > 0" class="coupon-pagination">
        <a-pagination
          v-model:current="ownedState.page"
          v-model:page-size="ownedState.pageSize"
          :total="ownedState.total"
          :page-size-options="[10, 20, 50]"
          show-total
          show-page-size
          @change="handlePageChange('owned')"
          @page-size-change="handlePageSizeChange('owned')"
        />
      </div>
    </template>

    <template v-else>
      <div class="coupon-list-shell">
        <data-state
          :loading-text="$t('shared.state.loading')"
          :empty-text="$t('shared.state.empty')"
          :loading="plazaState.loading"
          :empty="!plazaState.list.length"
          :description="$t('client.coupons.emptyPlaza')"
          :error="!!plazaState.error"
          :error-text="$t('common.loadFailed')"
          :error-detail="plazaState.error"
          :retry-text="$t('common.retry')"
          @retry="loadList('plaza')"
        >
          <div class="coupon-grid">
            <article v-for="item in plazaState.list" :key="item.id" class="coupon-item">
              <button class="coupon-item__detail" type="button" @click="openCouponDetail(item)">
                {{ $t('client.coupons.detail') }}
              </button>
              <div class="coupon-item__head">
                <div class="coupon-item__value">
                  <span>{{ resolveDiscountTypeLabel(item.discount_type) }}</span>
                  <strong>{{ resolveDiscountValue(item) }}</strong>
                </div>
                <a-tag :color="resolveStatusTheme(item)">
                  {{ item.status_label || item.status || '--' }}
                </a-tag>
              </div>
              <div class="coupon-item__body">
                <strong>{{ item.name || $t('client.coupons.couponNameFallback') }}</strong>
                <p>{{ item.description || item.status_reason || $t('client.coupons.plazaDescriptionFallback') }}</p>
                <div class="coupon-item__chips">
                  <span>{{ resolveThresholdText(item) }}</span>
                  <span>{{ resolveDiscountAmountText(item) }}</span>
                  <span v-if="item.first_order_only">{{ $t('client.coupons.firstOrderOnly') }}</span>
                  <span v-if="item.total_usage_limit">{{
                    $t('client.coupons.remainingStock', {
                      remaining: item.remaining_stock,
                      total: item.total_usage_limit,
                    })
                  }}</span>
                </div>
              </div>
              <div class="coupon-item__foot">
                <span>{{ item.validity_text || item.expires_at || '--' }}</span>
                <a-button
                  size="small"
                  type="primary"
                  :disabled="!item.can_claim"
                  :loading="claimingId === item.id"
                  @click="claimCoupon(item.id)"
                >
                  {{
                    item.can_claim ? $t('client.coupons.claim') : item.status_label || $t('client.coupons.notClaimable')
                  }}
                </a-button>
              </div>
            </article>
          </div>
        </data-state>
      </div>
      <div v-if="plazaState.total > 0" class="coupon-pagination">
        <a-pagination
          v-model:current="plazaState.page"
          v-model:page-size="plazaState.pageSize"
          :total="plazaState.total"
          :page-size-options="[10, 20, 50]"
          show-total
          show-page-size
          @change="handlePageChange('plaza')"
          @page-size-change="handlePageSizeChange('plaza')"
        />
      </div>
    </template>

    <a-drawer
      v-model:visible="detailVisible"
      :title="$t('client.coupons.detailTitle')"
      width="min(42rem, calc(100vw - 2rem))"
      unmount-on-close
      role="dialog"
      aria-modal="true"
      :aria-label="$t('client.coupons.detailTitle')"
      :footer="false"
    >
      <div v-if="selectedCoupon" class="coupon-detail">
        <section v-if="selectedCoupon.coupon_code" class="coupon-detail-section">
          <div class="coupon-detail-section__head">
            <h3>{{ $t('client.coupons.instanceCodeTitle') }}</h3>
            <span>{{ selectedCoupon.status_label || '--' }}</span>
          </div>
          <div class="coupon-detail-section__body">
            <div class="coupon-product-empty-grid">
              <span>{{ $t('client.coupons.instanceCode') }}</span>
              <strong>{{ selectedCoupon.coupon_code }}</strong>
            </div>
          </div>
        </section>
        <section class="coupon-detail-section">
          <div class="coupon-detail-section__head">
            <h3>{{ $t('client.coupons.applicableProductsTitle') }}</h3>
          </div>
          <div class="coupon-detail-section__body">
            <div v-if="mergedCouponProductHierarchy.length" class="coupon-hierarchy-sheet">
              <table class="coupon-hierarchy-table">
                <tbody>
                  <tr v-for="item in mergedCouponProductHierarchy" :key="item.productId">
                    <td v-if="item.level1Rowspan" :rowspan="item.level1Rowspan">{{ item.level1 || '--' }}</td>
                    <td v-if="item.level2Rowspan" :rowspan="item.level2Rowspan">{{ item.level2 || '--' }}</td>
                    <td v-if="item.level3Rowspan" :rowspan="item.level3Rowspan">{{ item.level3 || '--' }}</td>
                    <td>{{ item.productName || '--' }}</td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-else class="coupon-product-empty-grid">
              <span>{{ $t('client.coupons.applicableProducts') }}</span>
              <strong>{{ selectedCoupon.product_scope_text || $t('client.coupons.allProducts') }}</strong>
            </div>
          </div>
        </section>
      </div>
    </a-drawer>
  </section>
</template>
<script setup lang="ts">
import { IconSearch as SearchIcon } from '@arco-design/web-vue/es/icon';
import { computed } from 'vue';

import DataState from '@/components/state/DataState.vue';
import {
  resolveDiscountAmountText,
  resolveDiscountTypeLabel,
  resolveDiscountValue,
  resolveStatusTheme,
  resolveThresholdText,
  useCoupons,
} from '@/domains/marketing/useCoupons';
import type { CouponProductScopeItem } from '@/types/client';

const {
  activeTab,
  claimingId,
  detailVisible,
  selectedCoupon,
  ownedState,
  plazaState,
  currentState,
  currentStatusOptions,
  loadList,
  handleSearch,
  handlePageChange,
  handlePageSizeChange,
  switchTab,
  openCouponDetail,
  claimCoupon,
} = useCoupons();

interface CouponHierarchyItem {
  productId: number;
  level1: string;
  level2: string;
  level3: string;
  productName: string;
}

type MergedCouponHierarchyItem = CouponHierarchyItem & {
  index: number;
  level1Rowspan: number;
  level2Rowspan: number;
  level3Rowspan: number;
};

const couponProductHierarchy = computed(() => {
  const products = Array.isArray(selectedCoupon.value?.products) ? selectedCoupon.value.products : [];

  return products
    .map((item: CouponProductScopeItem): CouponHierarchyItem => ({
      productId: Number(item?.id || 0),
      level1: String(item?.type_label || item?.service_type_label || '--').trim() || '--',
      level2: String(item?.parent_group_name || item?.second_product_group_name || '--').trim() || '--',
      level3: String(item?.group_name || item?.third_product_group_name || '--').trim() || '--',
      productName: String(item?.name || item?.product_name || '--').trim() || '--',
    }))
    .filter((item: CouponHierarchyItem) => item.productId > 0 || item.productName !== '--');
});

const mergedCouponProductHierarchy = computed(() => mergeCouponProductHierarchy(couponProductHierarchy.value));

function mergeCouponProductHierarchy(data: CouponHierarchyItem[]): MergedCouponHierarchyItem[] {
  if (!data.length) return [];

  const sorted = [...data].sort((left, right) => {
    const level1 = String(left.level1 || '').localeCompare(String(right.level1 || ''), 'zh-CN');
    if (level1 !== 0) return level1;
    const level2 = String(left.level2 || '').localeCompare(String(right.level2 || ''), 'zh-CN');
    if (level2 !== 0) return level2;
    const level3 = String(left.level3 || '').localeCompare(String(right.level3 || ''), 'zh-CN');
    if (level3 !== 0) return level3;
    return String(left.productName || '').localeCompare(String(right.productName || ''), 'zh-CN');
  });

  const result: MergedCouponHierarchyItem[] = sorted.map((item, index) => ({
    ...item,
    index,
    level1Rowspan: 0,
    level2Rowspan: 0,
    level3Rowspan: 0,
  }));

  let i = 0;
  while (i < result.length) {
    let j = i + 1;
    while (j < result.length && result[j].level1 === result[i].level1) j += 1;
    result[i].level1Rowspan = j - i;
    i = j;
  }

  i = 0;
  while (i < result.length) {
    const level1End = i + result[i].level1Rowspan;
    let j = i;
    while (j < level1End) {
      let k = j + 1;
      while (k < level1End && result[k].level2 === result[j].level2) k += 1;
      result[j].level2Rowspan = k - j;
      j = k;
    }
    i = level1End;
  }

  i = 0;
  while (i < result.length) {
    const level2End = i + result[i].level2Rowspan;
    let j = i;
    while (j < level2End) {
      let k = j + 1;
      while (k < level2End && result[k].level3 === result[j].level3) k += 1;
      result[j].level3Rowspan = k - j;
      j = k;
    }
    i = level2End;
  }

  return result;
}
</script>
<style scoped lang="less">
.coupon-page {
  display: flex;
  flex-direction: column;
  gap: var(--fs-content-inset);
}

.coupon-filter-bar {
  display: grid;
  grid-template-columns: minmax(16rem, 1fr) minmax(10rem, 16rem);
  gap: 12px;
}

.coupon-list-shell {
  min-height: 14rem;
}

.coupon-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  width: fit-content;
}

.coupon-grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(18rem, 1fr));
  gap: 16px;
}

.coupon-item {
  position: relative;
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding: 24px 24px;
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-medium);
  box-shadow: var(--fs-panel-shadow);
}

.coupon-item__detail {
  position: absolute;
  top: 12px;
  right: 12px;
  color: rgb(var(--primary-6));
  background: transparent;
  border: 0;
  cursor: pointer;
  font-size: 12px;
  line-height: 1.5;
}

.coupon-item__head,
.coupon-item__foot {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
}

.coupon-item__value {
  display: flex;
  flex-direction: column;
  gap: 4px;

  span {
    color: rgb(var(--primary-6));
    font-size: 12px;
    line-height: 1.5;
    font-weight: 600;
  }

  strong {
    color: var(--color-text-1);
    font-size: 28px;
    line-height: 1.5;
  }
}

.coupon-item__body {
  display: flex;
  flex-direction: column;
  gap: 12px;
  min-width: 0;

  strong {
    overflow: hidden;
    color: var(--color-text-1);
    font-size: 14px;
    line-height: 1.5;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  p {
    margin: 0;
    overflow: hidden;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.coupon-item__chips {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;

  span {
    padding: 4px 8px;
    color: var(--color-text-2);
    background: var(--color-fill-2);
    border-radius: var(--border-radius-small);
    font-size: 12px;
    line-height: 1.5;
  }
}

.coupon-item__foot {
  margin-top: auto;
  padding-top: 12px;
  color: var(--color-text-2);
  border-top: thin solid var(--color-border-2);
  font-size: 12px;
  line-height: 1.5;
}

.coupon-pagination {
  display: flex;
  justify-content: flex-end;
  margin-top: 16px;
}

.coupon-detail {
  display: grid;
  gap: 16px;
}

.coupon-detail-section {
  display: grid;
  gap: 12px;
  padding: 24px 24px;
  background: var(--color-bg-2);
  border: thin solid var(--color-border-2);
  border-radius: var(--border-radius-large);
}

.coupon-detail-section__head {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  min-width: 0;

  h3 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 20px;
    line-height: 1.5;
  }

  span {
    overflow: hidden;
    max-width: 60%;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
    text-align: right;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.coupon-detail-section__body {
  display: grid;
  gap: 12px;
}

.coupon-product-empty-grid {
  display: grid;
  grid-template-columns: minmax(7rem, 9rem) minmax(0, 1fr);
  overflow: hidden;
  min-height: 3rem;
  border: 0.0625rem solid var(--color-border-3);
  border-radius: var(--border-radius-medium);

  span,
  strong {
    display: flex;
    align-items: center;
    min-width: 0;
    padding: 8px 16px;
    font-size: 12px;
    line-height: 1.5;
  }

  span {
    color: var(--color-text-2);
    background: var(--color-fill-2);
    border-right: 0.0625rem solid var(--color-border-3);
  }

  strong {
    color: var(--color-text-1);
    font-weight: 600;
  }
}

.coupon-hierarchy-sheet {
  overflow: hidden;
  border: 0.0625rem solid var(--color-border-3);
  border-radius: var(--border-radius-medium);
  background: var(--color-bg-2);
}

.coupon-hierarchy-table {
  width: 100%;
  border-collapse: collapse;
  table-layout: fixed;

  td {
    padding: 8px 16px;
    border-right: 0.0625rem solid var(--color-border-3);
    border-bottom: 0.0625rem solid var(--color-border-3);
    color: var(--color-text-1);
    font-size: 12px;
    line-height: 1.5;
    line-height: 1.5;
    text-align: left;
    vertical-align: middle;
    overflow-wrap: anywhere;
    background: var(--color-bg-2);
  }

  td[rowspan] {
    font-weight: 600;
    background: var(--color-bg-2);
  }

  td:last-child {
    border-right: 0;
  }

  tbody tr:last-child td {
    border-bottom: 0;
  }
}

@media (width < @screen-sm-rem) {
  .coupon-filter-bar,
  .coupon-grid {
    grid-template-columns: 1fr;
  }

  .coupon-pagination {
    justify-content: flex-start;
    overflow-x: auto;
  }

  .coupon-product-empty-grid {
    grid-template-columns: 6rem minmax(0, 1fr);
  }

  .coupon-detail-section__head {
    align-items: flex-start;
    flex-direction: column;

    span {
      max-width: 100%;
      text-align: left;
      white-space: normal;
    }
  }

  .coupon-hierarchy-sheet {
    overflow-x: auto;
  }

  .coupon-hierarchy-table {
    min-width: 28rem;
  }
}
</style>
