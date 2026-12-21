<template>
  <!--
    结算栏的唯一实现：列表式/卡片式、桌面右侧栏/手机吸底，全部复用这一份。

    为什么要有它：此前三处各写一套（列表式右侧栏只有按钮、卡片式配置页自带价格
    +区域 +OS、手机吸底又是第三份），同一个「立即购买」在不同入口价格排版、折扣说明、
    优惠券与费用明细入口都不一样——用户看到的就是「同一个商品两副模样」。
    现在差异只由 variant 决定，其余全部一致。

    variant:
      rail     —— 桌面右侧栏内的常驻块（跟在费用明细下方）
      anchored —— 手机吸底（含优惠券 / 商品介绍 / 费用明细入口，页面滚走时价格仍可见）
  -->
  <div class="checkout-bar" :class="`checkout-bar--${variant}`">
    <div class="checkout-bar-inner">
      <div class="checkout-bar-main">
        <div class="checkout-bar-label">{{ label }}</div>

        <div class="checkout-bar-price">
          <template v-if="loading">
            <span class="checkout-bar-symbol">¥</span>
            <span class="checkout-bar-num checkout-bar-num--loading">…</span>
          </template>
          <template v-else-if="hasDiscount">
            <span class="checkout-bar-symbol">¥</span>
            <span class="checkout-bar-num">{{ agentAmount }}</span>
            <span class="checkout-bar-discount-group">
              <em v-if="discountPercent" class="checkout-bar-discount-tag">{{
                discountPercent
              }}</em>
              <span class="checkout-bar-original"
                >¥{{ agentOriginalAmount }}</span
              >
            </span>
          </template>
          <template v-else-if="trialBadge">
            <span class="checkout-bar-cycle">{{ trialBadge }}</span>
            <span class="checkout-bar-symbol">¥</span>
            <span class="checkout-bar-num">{{ amount }}</span>
          </template>
          <template v-else>
            <span class="checkout-bar-symbol">¥</span>
            <span class="checkout-bar-num">{{ amount }}</span>
          </template>
          <span v-if="cycleSuffix" class="checkout-bar-cycle">{{
            cycleSuffix
          }}</span>
        </div>

        <!-- 折扣说明独占一行：塞进 meta 行会在 390px 下与库存/周期挤成两三行 -->
        <div v-if="discountNote" class="checkout-bar-discount-note">
          {{ discountNote }}
        </div>

        <div v-if="metaChips.length" class="checkout-bar-meta">
          <span v-for="chip in metaChips" :key="chip">{{ chip }}</span>
          <!-- 桌面右侧栏里本来就有优惠券面板，再放一个入口就是重复；只有吸底条需要 -->
          <button
            v-if="couponLabel && variant === 'anchored'"
            type="button"
            class="checkout-bar-chip-btn"
            @click="$emit('coupon')"
          >
            {{ couponLabel }}
          </button>
        </div>

        <div
          v-if="variant === 'anchored' && links.length"
          class="checkout-bar-links"
        >
          <button
            v-for="link in links"
            :key="link.key"
            type="button"
            class="checkout-bar-link"
            @click="$emit('link', link.key)"
          >
            <el-icon class="checkout-bar-link-icon"><Document /></el-icon>
            {{ link.label }}
          </button>
        </div>
      </div>

      <button
        class="checkout-bar-action"
        :disabled="actionDisabled"
        :class="{ 'is-loading': actionLoading, 'is-sold-out': soldOut }"
        @click="$emit('action')"
      >
        <span>{{ displayActionLabel }}</span>
      </button>
    </div>
  </div>
</template>
<script setup>
import { Document } from "@element-plus/icons-vue";
import { computed } from "vue";

import { t } from "@/locales";

defineOptions({ name: "WebsiteProductCheckoutBar" });

const props = defineProps({
  /** rail（右侧栏内）| anchored（手机吸底） */
  variant: { type: String, default: "rail" },
  label: { type: String, default: () => t("product.detail.totalCost") },
  loading: { type: Boolean, default: false },

  /** 普通总价（已格式化） */
  amount: { type: String, default: "0.00" },
  /** 代理/折扣后的实付价 */
  agentAmount: { type: String, default: "0.00" },
  agentOriginalAmount: { type: String, default: "0.00" },
  hasDiscount: { type: Boolean, default: false },
  discountPercent: { type: String, default: "" },
  /** 折扣来源说明（如「黄金会员 9 折」） */
  discountNote: { type: String, default: "" },
  /** 试用周期的徽标文案；有值时价格按试用展示 */
  trialBadge: { type: String, default: "" },
  /** 价格后缀（/月、/年），试用时留空 */
  cycleSuffix: { type: String, default: "" },

  /** meta 行：库存、周期、区域、系统等 */
  metaChips: { type: Array, default: () => [] },
  /** 优惠券入口文案；为空不显示 */
  couponLabel: { type: String, default: "" },

  /** anchored 才显示的入口（商品介绍 / 费用明细） */
  links: { type: Array, default: () => [] },

  actionLabel: { type: String, default: () => t("product.list.buyNow") },
  actionDisabled: { type: Boolean, default: false },
  actionLoading: { type: Boolean, default: false },
  soldOut: { type: Boolean, default: false },
});

defineEmits(["action", "coupon", "link"]);

/**
 * 按钮文案只在组件里定一次：售罄与提交中优先，其余用调用方给的主文案。
 * 三个入口以前各写一遍三元表达式，漏一处就会出现「售罄还能点购买」这种错位。
 */
const displayActionLabel = computed(() => {
  if (props.soldOut) return t("product.card.soldOut");
  if (props.actionLoading) return t("product.list.submitting");
  return props.actionLabel;
});
</script>
<style scoped lang="scss">
.checkout-bar {
  /* 右侧栏内：跟在费用明细下方，与上方内容留一点间距 */
  &--rail {
    margin-top: 12px;
  }

  /* 手机吸底：固定条 + 安全区 */
  &--anchored {
    position: fixed;
    right: 0;
    bottom: 0;
    left: 0;
    z-index: 30;
    display: block;
    padding: 10px 12px calc(10px + env(safe-area-inset-bottom, 0px));
    background: rgba(247, 248, 250, 0.94);
    backdrop-filter: blur(10px);
    -webkit-backdrop-filter: blur(10px);
    border-top: 1px solid rgba(208, 211, 217, 0.78);
  }
}

.checkout-bar-inner {
  display: flex;
  gap: 12px;
  align-items: center;
  padding: 10px 12px;
  background: rgba(255, 255, 255, 0.98);
  border: 1px solid #e8e8e8;
  border-radius: 6px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);

  .checkout-bar--rail & {
    padding: 0;
    background: none;
    border: 0;
    box-shadow: none;
  }
}

.checkout-bar-main {
  flex: 1;
  min-width: 0;
}

.checkout-bar-label {
  font-size: 11px;
  line-height: 1;
  color: #86909c;
}

.checkout-bar-price {
  display: flex;
  gap: 2px;
  align-items: baseline;
  margin-top: 6px;
  color: #165dff;

  /* 窄屏（内嵌 WebView ~360px）下原价与折扣标签不折行 */
  .checkout-bar-original,
  .checkout-bar-discount-tag {
    white-space: nowrap;
  }
}

.checkout-bar-symbol {
  font-size: 14px;
  font-weight: 700;
}

.checkout-bar-num {
  font-size: 24px;
  font-weight: 700;
  line-height: 1;

  &--loading {
    opacity: 0.6;
  }
}

.checkout-bar-discount-group {
  display: inline-flex;
  gap: 4px;
  align-items: baseline;
  margin-left: 4px;
}

.checkout-bar-discount-tag {
  padding: 0 4px;
  font-size: 11px;
  font-style: normal;
  font-weight: 600;
  color: #e37318;
  background: rgba(227, 115, 24, 0.1);
  border-radius: 3px;
}

.checkout-bar-original {
  font-size: 11px;
  color: #86909c;
  text-decoration: line-through;
}

.checkout-bar-cycle {
  margin-left: 2px;
  font-size: 12px;
  color: #86909c;
}

.checkout-bar-discount-note {
  margin-top: 6px;
  font-size: 11px;
  font-weight: 600;
  line-height: 1.5;
  color: #e37318;
}

.checkout-bar-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 8px;
  margin-top: 6px;
  font-size: 11px;
  line-height: 1.5;
  color: #4e5969;

  span {
    min-width: 0;
  }
}

.checkout-bar-chip-btn {
  padding: 0;
  font-size: 11px;
  color: #165dff;
  cursor: pointer;
  background: none;
  border: 0;

  &:hover {
    text-decoration: underline;
  }
}

.checkout-bar-links {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  margin-top: 8px;
}

.checkout-bar-link {
  display: inline-flex;
  gap: 4px;
  align-items: center;
  padding: 0;
  font-size: 11px;
  color: #4e5969;
  cursor: pointer;
  background: none;
  border: 0;

  &:hover {
    color: #165dff;
  }
}

.checkout-bar-link-icon {
  font-size: 12px;
}

.checkout-bar-action {
  flex-shrink: 0;
  width: 112px;
  height: 44px;
  font-size: 14px;
  font-weight: 600;
  color: #fff;
  cursor: pointer;
  background: linear-gradient(135deg, #165dff 0%, #4080ff 100%);
  border: none;
  border-radius: 3px;

  .checkout-bar--rail & {
    width: 100%;
    margin-top: 10px;
  }

  &:hover:not(:disabled) {
    background: linear-gradient(135deg, #0e4fd8 0%, #2f6fee 100%);
  }

  &:disabled {
    cursor: not-allowed;
    opacity: 0.6;
  }

  &.is-sold-out {
    background: linear-gradient(135deg, #b91c1c 0%, #ef4444 100%);
  }

  &.is-loading {
    cursor: progress;
  }
}

/* 右侧栏不需要整行按钮的固定宽度：占满栏宽更稳，也避免价格长时被挤 */
.checkout-bar--rail .checkout-bar-inner {
  flex-direction: column;
  align-items: stretch;
}
</style>
