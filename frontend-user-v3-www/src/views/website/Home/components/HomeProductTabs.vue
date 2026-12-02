<template>
  <section
    class="product-tabs-section"
    v-reveal
    :aria-busy="loading ? 'true' : 'false'"
  >
    <div class="container">
      <header class="product-tabs__head">
        <h2 class="product-tabs__title">{{ $t("home.products.title") }}</h2>
        <p class="product-tabs__desc">
          {{ appStore.siteName }}
          {{ $t("home.products.techDeliveryDesc") }}
          <router-link to="/products" class="product-tabs__more">
            {{ $t("home.products.viewAll") }}
            <el-icon><ArrowRight /></el-icon>
          </router-link>
        </p>
      </header>

      <div
        class="product-tabs__list"
        role="tablist"
        :aria-label="$t('seoLanding.productCategories')"
      >
        <button
          v-for="item in enterpriseServiceItems"
          :key="item.key"
          type="button"
          role="tab"
          class="product-tabs__tab"
          :class="{ 'is-active': item.key === activeEnterpriseServiceKey }"
          :aria-selected="item.key === activeEnterpriseServiceKey"
          :tabindex="item.key === activeEnterpriseServiceKey ? 0 : -1"
          @click="activateEnterpriseService(item.key)"
        >
          {{ item.label }}
        </button>
      </div>

      <div class="product-tabs__grid">
        <button
          v-for="card in activeEnterpriseService.cards"
          :key="`${activeEnterpriseService.key}-${card.key}`"
          type="button"
          class="product-card"
          @click="router.push(card.path)"
        >
          <!-- 分组图标：后台给分组配了图标就画图标，没配则用名称缩写兜底，不会是空白方块 -->
          <span
            v-if="card.icon"
            class="product-card__icon"
            :class="`product-card__icon--${card.icon.kind}`"
            aria-hidden="true"
          >
            <el-icon v-if="card.icon.kind === 'icon'">
              <component :is="card.icon.component" />
            </el-icon>
            <span v-else class="product-card__icon-text">{{
              card.icon.text
            }}</span>
          </span>
          <strong class="product-card__title">{{ card.title }}</strong>
          <p class="product-card__desc">{{ card.desc }}</p>
          <span class="product-card__cta">
            {{ $t("home.products.buyNow") }}
            <el-icon><ArrowRight /></el-icon>
          </span>
        </button>
      </div>
    </div>
  </section>
</template>

<script setup>
import { computed, shallowRef, watch } from "vue";
import { useRouter } from "vue-router";
import { ElIcon } from "element-plus/es/components/icon/index.mjs";
import { ArrowRight } from "@element-plus/icons-vue";
import { resolveGroupIcon } from "@/utils/productGroupIcon";
import { useAppStore } from "@/stores/app";
// t 必须导入到 script 块里：模板下方用 t('home.products.emptyCategory') 直接取文案。
// 之前这行 import 被写在了 <template> 之外（文件第 1 行），SFC 解析器直接忽略，
// 运行时抛 ReferenceError: t is not defined。
import { t } from "@/locales";
import { buildWebsiteProductPath } from "@/utils/productRoute";
import { resolveProductDisplayName } from "@/utils/websiteProductConfig";

const EMPTY_LIST = Object.freeze([]);

const props = defineProps({
  loading: {
    type: Boolean,
    default: false,
  },
  productTypes: {
    type: Array,
    default: () => [],
  },
  rootGroups: {
    type: Array,
    default: () => [],
  },
  groupCatalogMap: {
    type: Object,
    default: () => ({}),
  },
});

const router = useRouter();
const appStore = useAppStore();
const activeEnterpriseServiceKey = shallowRef("");
const resolvedProductTypes = computed(() => {
  if (props.productTypes.length) {
    return props.productTypes;
  }

  return deriveProductTypesFromGroups(props.rootGroups);
});

const activeEnterpriseType = computed(
  () =>
    resolvedProductTypes.value.find(
      (item) => item.value === activeEnterpriseServiceKey.value,
    ) ||
    resolvedProductTypes.value[0] ||
    null,
);

const activeEnterpriseGroups = computed(() => {
  const activeTypeValue = activeEnterpriseType.value?.value || "";
  return props.rootGroups.filter(
    (group) =>
      activeTypeValue === "" ||
      group.first_product_group_code === activeTypeValue,
  );
});

const activeEnterpriseCards = computed(() =>
  activeEnterpriseGroups.value.map((group, index) => {
    const groupId = Number(group?.id || 0);
    const summary = props.groupCatalogMap[groupId] || null;
    const primaryProduct = resolveEnterprisePrimaryProduct(group, summary);

    return {
      key: String(groupId || index + 1),
      icon: resolveGroupIcon(group?.icon_resolved, group?.name || ""),
      title:
        group?.name || t("home.products.groupFallback", { index: index + 1 }),
      desc: resolveEnterpriseCategoryDesc(
        group,
        summary,
        primaryProduct,
        activeEnterpriseGroups.value.length === 1,
      ),
      path: resolveEnterpriseCategoryPath(group, primaryProduct),
    };
  }),
);

const activeEnterpriseService = computed(() => {
  const cards = activeEnterpriseCards.value.length
    ? activeEnterpriseCards.value
    : [
        {
          key: "catalog",
          title: t("home.products.categoryCatalog", {
            name:
              activeEnterpriseType.value?.label ||
              t("home.products.currentCategory"),
          }),
          desc: t("home.products.emptyCategory"),
          path: "/products",
        },
      ];

  return {
    key: activeEnterpriseType.value?.value || "",
    cards,
  };
});

const enterpriseServiceItems = computed(() =>
  resolvedProductTypes.value.map((type, index) => ({
    key: type.value || String(Number(type.id || index + 1)),
    id: Number(type.id || index + 1),
    label:
      type.label || t("home.products.categoryFallback", { index: index + 1 }),
  })),
);

function deriveProductTypesFromGroups(groups) {
  if (!groups.length) {
    return EMPTY_LIST;
  }

  const map = new Map();

  groups.forEach((group, index) => {
    const value = String(group?.first_product_group_code || "");

    if (!value) {
      return;
    }

    const current = map.get(value) || {
      id: Number(group?.product_type_id || index + 1),
      value,
      label:
        group?.first_product_group_name ||
        t("home.products.categoryFallback", { index: index + 1 }),
      group_count: 0,
      product_count: 0,
    };

    current.group_count += 1;
    current.product_count += Number(group?.product_count || 0);
    map.set(value, current);
  });

  return Array.from(map.values());
}

function activateEnterpriseService(key) {
  activeEnterpriseServiceKey.value = String(key);
}

function resolveEnterpriseCategoryDesc(
  group,
  summary,
  primaryProduct,
  soloGroup = false,
) {
  const featuredName = resolveProductDisplayName(summary?.featured_product);
  if (featuredName) {
    return t("home.products.recommendedIntro", { name: featuredName });
  }

  const previewName = resolveProductDisplayName(primaryProduct?.product);
  if (previewName) {
    return t("home.products.recommendedIntro", { name: previewName });
  }

  if (group?.slogan) {
    return group.slogan;
  }

  const totalProducts = Number(group?.product_count || 0);
  // 走查 #9：分类下只有 1 张分组卡时，「已上架 N 款在售商品」的分组级统计
  // 与看到的卡片数（1 张）对不上，观感像统计错位；改用不带数字的引导文案。
  if (soloGroup) {
    return t("home.products.soloGroupIntro", {
      category: group?.product_type_label || t("home.products.currentCategory"),
    });
  }

  return t("home.products.groupIntro", {
    category: group?.product_type_label || t("home.products.currentCategory"),
    count: totalProducts,
  });
}

function resolveEnterpriseCategoryPath(group, primaryProduct) {
  // 类型段用 slug（旧数据回退 code），与选购页统一路由保持一致
  const typeSegment = String(
    group?.first_product_group_slug || group?.first_product_group_code || "",
  );
  const groupId = Number(group?.id || 0);

  if (!primaryProduct?.product) {
    return typeSegment && groupId > 0
      ? buildWebsiteProductPath({ typeSlug: typeSegment, groupId })
      : "/products";
  }

  return buildWebsiteProductPath({
    typeSlug: typeSegment,
    groupId,
    childGroupId: Number(primaryProduct.childGroupId || 0),
    productId: Number(primaryProduct.product?.id || 0),
  });
}

function resolveEnterprisePrimaryProduct(group, summary) {
  const featuredProduct =
    summary?.featured_product && typeof summary.featured_product === "object"
      ? summary.featured_product
      : null;

  if (featuredProduct) {
    const productGroupId = Number(
      featuredProduct?.effective_product_group_id || 0,
    );
    return {
      product: featuredProduct,
      childGroupId:
        productGroupId > 0 && productGroupId !== Number(group?.id || 0)
          ? productGroupId
          : 0,
    };
  }

  const previewProduct = Array.isArray(summary?.preview_products)
    ? summary.preview_products[0]
    : null;

  if (previewProduct && typeof previewProduct === "object") {
    const productGroupId = Number(
      previewProduct?.effective_product_group_id || 0,
    );
    return {
      product: previewProduct,
      childGroupId:
        productGroupId > 0 && productGroupId !== Number(group?.id || 0)
          ? productGroupId
          : 0,
    };
  }

  return null;
}

watch(
  () => enterpriseServiceItems.value.map((item) => item.key).join("|"),
  () => {
    if (!enterpriseServiceItems.value.length) {
      activeEnterpriseServiceKey.value = "";
      return;
    }

    const currentExists = enterpriseServiceItems.value.some(
      (item) => item.key === activeEnterpriseServiceKey.value,
    );

    if (!currentExists) {
      activeEnterpriseServiceKey.value = enterpriseServiceItems.value[0].key;
    }
  },
  { immediate: true },
);
</script>

<style scoped lang="scss">
.container {
  width: min(1200px, calc(100% - 48px));
  margin: 0 auto;
}

.product-tabs-section {
  position: relative;
  padding: 72px 0 80px;
  background: #ffffff;
}

.product-tabs__head {
  text-align: center;
}

.product-tabs__title {
  margin: 0;
  color: #0f172a;
  font-size: clamp(26px, 2.4vw, 30px);
  font-weight: 700;
  line-height: 1.28;
  letter-spacing: -0.01em;
}

.product-tabs__desc {
  max-width: 760px;
  margin: 12px auto 0;
  color: #5b6b82;
  font-size: 14px;
  line-height: 1.8;
}

.product-tabs__more {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  margin-left: 8px;
  color: $color-primary;
  font-weight: 500;
  text-decoration: none;
  transition: color 0.2s ease;
}

.product-tabs__more:hover {
  color: $color-primary-hover;
}

.product-tabs__more .el-icon {
  font-size: 12px;
}

.product-tabs__list {
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: 0 32px;
  margin: 34px auto 28px;
  border-bottom: 1px solid rgba(15, 23, 42, 0.08);
}

/* ≤768：分类多、横向挤不下，改为单行滚动轨（与落地页方案 tab 同型），
   避免居中折行产生的孤字尾行与贴边挤压 */
@media (max-width: 768px) {
  .product-tabs__list {
    flex-wrap: nowrap;
    justify-content: flex-start;
    gap: 0 22px;
    overflow-x: auto;
    scrollbar-width: none;

    &::-webkit-scrollbar {
      display: none;
    }
  }

  .product-tabs__tab {
    flex: 0 0 auto;
    padding: 8px 6px 16px;
  }
}

.product-tabs__tab {
  position: relative;
  padding: 8px 2px 16px;
  border: none;
  background: transparent;
  color: #556274;
  font-size: 15px;
  font-weight: 500;
  line-height: 1.5;
  cursor: pointer;
  transition: color 0.2s ease;
}

.product-tabs__tab:hover {
  color: $color-primary;
}

.product-tabs__tab::after {
  content: "";
  position: absolute;
  left: 50%;
  bottom: -1px;
  width: 0;
  height: 2px;
  background: $color-primary;
  transform: translateX(-50%);
  transition: width 0.2s ease;
}

.product-tabs__tab.is-active {
  color: $color-primary;
  font-weight: 600;
}

.product-tabs__tab.is-active::after {
  width: 100%;
}

.product-tabs__grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 16px;
}

.product-card {
  position: relative;
  display: flex;
  flex-direction: column;
  align-items: stretch;
  gap: 8px;
  min-height: 100px;
  padding: 14px 20px 12px;
  border: 1px solid #e5eaf3;
  border-radius: 6px;
  background: #ffffff;
  text-align: left;
  cursor: pointer;
  appearance: none;
  overflow: hidden;
  transition:
    border-color 0.2s ease,
    box-shadow 0.2s ease;
}

.product-card:hover {
  border-color: rgba($color-primary, 0.4);
  box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
}

/* 卡片图标：图标模式画矢量图，文字模式用名称缩写兜底 */
.product-card__icon {
  display: inline-grid;
  place-items: center;
  width: 36px;
  height: 36px;
  margin-bottom: 4px;
  border-radius: $sm-border-radius;
  background: rgba($color-primary, 0.1);
  color: $color-primary;
  font-size: 18px;
  line-height: 1;
  flex-shrink: 0;
  transition:
    background 0.2s ease,
    transform 0.2s ease;
}

.product-card__icon-text {
  font-size: 13px;
  font-weight: 700;
  letter-spacing: -0.02em;
}

.product-card:hover .product-card__icon {
  background: rgba($color-primary, 0.16);
  transform: translateY(-1px);
}

.product-card__title {
  flex: 1;
  min-width: 0;
  color: #111827;
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.product-card__desc {
  margin: 0;
  color: #5b6b82;
  font-size: 13px;
  line-height: 1.78;
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}

.product-card__cta {
  display: inline-flex;
  align-items: center;
  align-self: flex-end;
  gap: 4px;
  margin-top: auto;
  color: $color-primary;
  font-size: 13px;
  font-weight: 600;
  opacity: 0;
  transition: opacity 0.2s ease;
}

.product-card:hover .product-card__cta {
  opacity: 1;
}

@media (max-width: 1180px) {
  .product-tabs__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 960px) {
  .product-tabs__desc {
    font-size: 13px;
  }

  .product-tabs__tab {
    font-size: 14px;
  }
}

@media (max-width: 640px) {
  .product-tabs-section {
    padding: 48px 0 56px;
  }

  .product-tabs__title {
    font-size: 20px;
  }

  .product-tabs__grid {
    grid-template-columns: 1fr;
  }
}
</style>
