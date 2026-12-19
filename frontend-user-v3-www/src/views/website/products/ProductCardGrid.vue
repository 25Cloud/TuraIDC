<template>
  <div class="product-card-grid">
    <article
      v-for="card in cards"
      :key="card.id"
      class="product-card"
      :class="{ 'product-card--sold-out': card.soldOut }"
    >
      <header class="product-card-head">
        <div class="product-card-tags">
          <span v-if="card.typeLabel" class="product-card-type">
            <!-- 一级分组图标只走内置图标库（Element Plus 映射），图片图标已下线 -->
            <span
              v-if="card.typeIcon && card.typeIcon.kind === 'icon'"
              class="product-card-type-icon"
              aria-hidden="true"
            >
              <el-icon><component :is="card.typeIcon.component" /></el-icon>
            </span>
            {{ card.typeLabel }}
          </span>
          <span
            v-if="card.stock"
            class="product-card-flag"
            :class="`product-card-flag--${card.stock.tone}`"
            >{{ card.stock.text }}</span
          >
        </div>
        <!-- 商品卡名不是文档大纲成员：保持 p 语义，避免 sr-only h1 之后跳级到 h3（axe heading-order） -->
        <p class="product-card-name" :title="card.name">{{ card.name }}</p>
      </header>

      <div class="product-card-body">
        <!--
          描述与详情页同源（products.description），后台填写的富文本片段落库前已过
          白名单消毒；自动生成的描述是「键: 值」列表，不含下单时才选的系统维度。
          整段完整展示，不做截断——卡片描述必须和点进配置页看到的一致。
        -->
        <!-- 描述渲染收在 ProductDescriptionBlock：卡片、列表式商品介绍、移动端
             商品介绍抽屉共用同一份，换哪个形态看到的描述都一致。 -->
        <ProductDescriptionBlock
          v-if="card.description"
          :html="card.description"
          compact
        />
        <p v-else class="product-card-desc product-card-desc--empty">
          {{ $t("product.card.noDescription") }}
        </p>
      </div>

      <footer class="product-card-foot">
        <!-- 价格与试用角标纵向同侧：试用角标是价格的补充信息，横向塞在
             价格与购买按钮之间会把三者挤在一行（手机端实测过挤）。 -->
        <div class="product-card-pricing">
          <div class="product-card-price">
            <template v-if="card.price.hasAgentPrice">
              <!-- 两行式与目录页同款：折后价在上，折扣标签 + 划线原价收进第二行小字。
                 外层用 stack 承载两行，main 里再排 ¥ 与金额 —— 容器保持单行
                 baseline，让无折扣分支（symbol/amount/cycle 同行）不受影响。
                 划线原价只出现在 agent-price-meta 里：重复一份 = 原价显示两次。 -->
              <span class="agent-price-stack">
                <span class="agent-price-main">
                  <span class="price-symbol">¥</span>
                  <strong class="price-amount">{{
                    card.price.agentAmount
                  }}</strong>
                </span>
                <span class="agent-price-meta">
                  <em v-if="card.price.agentPercent" class="discount-tag">{{
                    card.price.agentPercent
                  }}</em>
                  <span class="agent-price-original"
                    >¥{{ card.price.agentOriginal }}</span
                  >
                </span>
              </span>
            </template>
            <template v-else-if="card.price.listAmount">
              <span class="price-symbol">¥</span>
              <strong class="price-amount">{{ card.price.listAmount }}</strong>
              <span class="price-cycle">/{{ card.price.listCycle }}</span>
            </template>
            <template v-else>{{ $t("product.card.priceOnRequest") }}</template>
          </div>
          <!-- 试用角标：可试用时在价格下方补一行「试用 N 小时/天 ¥X」，
             与购买页的周期按钮同一口径（后端 trial 块）。 -->
          <span v-if="card.price.trialEnabled" class="product-card-trial"
            >{{ card.price.trialText }} · ¥{{ card.price.trialAmount }}</span
          >
        </div>
        <!-- 走查 #12：售罄卡不放灰禁用的「立即选购」假按钮（灰色主按钮在整排
             蓝色按钮里语义不清），改为与顶部库存徽标同色的「已售罄」标签。 -->
        <span v-if="card.soldOut" class="product-card-soldout">{{
          $t("product.card.soldOut")
        }}</span>
        <el-button
          v-else
          type="primary"
          class="product-card-buy"
          @mouseenter="preloadProductDetail"
          @focus="preloadProductDetail"
          @click="openConfigure(card.configurePath)"
        >
          {{ $t("product.card.buyNow") }}
        </el-button>
      </footer>
    </article>

    <el-empty
      v-if="!cards.length"
      class="product-card-empty"
      :description="$t('product.card.empty')"
    />
  </div>
</template>

<script setup>
import { computed } from "vue";
import { useRouter } from "vue-router";
import { t } from "@/locales";
import {
  resolveProductDisplayName,
  resolveProductTypeLabel,
} from "@/utils/websiteProductConfig";
import { resolveProductTypeIcon } from "@/utils/productGroupIcon";
import { buildWebsiteProductPath } from "@/utils/productRoute";
import ProductDescriptionBlock from "./ProductDescriptionBlock.vue";
import { preloadProductDetail } from "./productDetailPreload";
import { resolveCardPrice } from "./productPrice";

const props = defineProps({
  products: {
    type: Array,
    default: () => [],
  },
  // 卡片是否展示库存由后台「商品展示」页面控制；售罄标记不受这个开关影响
  showStock: {
    type: Boolean,
    default: true,
  },
  // 一级分组图标映射（选购页把类型列表转成「类型值 → icon_resolved」）
  typeIcons: {
    type: Object,
    default: () => ({}),
  },
});

const router = useRouter();

/**
 * 库存徽标：售罄永远展示（关系到能不能下单），
 * 库存充足 / 仅剩 N 台只在后台开启「卡片显示库存」时展示。
 */
function resolveStockBadge(product) {
  const stock = Number(product?.stock);

  if (!Number.isFinite(stock)) {
    return null;
  }

  if (stock === 0) {
    return { tone: "danger", text: t("product.card.soldOut") };
  }

  if (!props.showStock) {
    return null;
  }

  if (stock > 0 && stock <= 10) {
    return {
      tone: "warn",
      text: t("product.card.stockLeft", { count: stock }),
    };
  }

  if (stock === -1 || stock > 10) {
    return { tone: "ok", text: t("product.card.inStock") };
  }

  return null;
}

/**
 * 卡片式是「选商品 → 进配置页」两步，与魔方 public/themes/cart/default/product.tpl
 * 同构：卡片只承担辨认与比价，具体配置交给商品配置页。
 *
 * 配置页地址与列表式完全一致（/products/{typeSlug}/{groupId}/{childGroupId}/{productId}）：
 * 卡片式用户与列表式用户互相分享链接时，对方也能打开同一台商品，
 * 只是渲染成各自偏好/后台默认的形态。
 * 整张卡片不绑跳转——只有「立即选购」按钮能进配置页，避免浏览描述时误触。
 */
const cards = computed(() =>
  (props.products || []).map((product) => {
    const id = Number(product?.id || 0);
    const path = buildWebsiteProductPath({
      typeSlug: String(
        product?.first_product_group_slug ||
          product?.first_product_group_code ||
          "",
      ).trim(),
      groupId: Number(product?.second_product_group_id || 0),
      childGroupId: Number(product?.third_product_group_id || 0),
      productId: id,
    });

    return {
      id,
      name: resolveProductDisplayName(product),
      // 商品类型作为卡片左上角的识别标签：优先用一级分组名。
      // 后端 product_type 映射不到业务枚举时会给出兜底「其他」（如 NAT服务器），
      // 此时必须回退到接口已经返回的 first_product_group_name，而不是把「其他」印上去。
      typeLabel: resolveProductTypeLabel(product),
      // 卡片左上角类型标签前的图标：与左侧目录同一套解析
      typeIcon: resolveProductTypeIcon(product, props.typeIcons),
      description: String(product?.description_html || ""),
      soldOut: Number(product?.stock ?? -1) === 0,
      stock: resolveStockBadge(product),
      price: resolveCardPrice(product),
      // 缺少层级字段的历史数据退回旧的单段商品地址（会规范成四段）
      configurePath: path === "/products" ? `/products/${id}` : path,
    };
  }),
);

function openConfigure(path) {
  if (!path) {
    return;
  }

  router.push(path);
}
</script>

<style scoped lang="scss" src="./productCardGrid.scss"></style>
