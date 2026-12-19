<template>
  <!--
    价格明细表（配置名 / 配置详情 / 价格 + 合计）：列表式移动端抽屉与卡片式
    配置页共用一份。列宽用 grid 固定，三项都对齐，不会因为配置名长短跳列。
  -->
  <div class="cost-table-card">
    <div class="cost-table-head">
      <span>{{ t("product.list.costDetailsLabel") }}</span>
      <strong>{{
        t("product.list.costRowsCount", { count: rows.length })
      }}</strong>
    </div>
    <div class="cost-table">
      <div class="cost-table-header">
        <span>{{ t("product.list.configName") }}</span>
        <span>{{ t("product.list.configDetail") }}</span>
        <span>{{
          discounted
            ? t("product.list.priceDiscounted")
            : t("product.list.priceNoDiscount")
        }}</span>
      </div>
      <div class="cost-table-row" v-for="row in rows" :key="row.key">
        <span class="cost-table-name">{{ row.label }}</span>
        <span class="cost-table-detail">{{ row.detail }}</span>
        <span class="cost-table-amount">¥{{ row.amount }}</span>
      </div>
      <div class="cost-table-total">
        <span>{{ t("product.list.grandTotalLabel") }}</span>
        <strong>¥{{ total }}</strong>
      </div>
    </div>
  </div>
</template>
<script setup>
import { t } from "@/locales";

defineOptions({ name: "WebsiteProductCostTable" });

defineProps({
  /** [{ key, label, detail, amount }]，amount 为已格式化的金额字符串 */
  rows: { type: Array, default: () => [] },
  /** 合计（已格式化） */
  total: { type: String, default: "0.00" },
  /** 是否命中折扣/优惠券：决定价格列标题用「折后价」还是「原价」 */
  discounted: { type: Boolean, default: false },
});
</script>
<style scoped lang="scss">
.cost-table-card {
  background: #fff;
}

.cost-table-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 14px 16px;
  font-size: 14px;
  color: $text-color-primary;

  strong {
    font-weight: 600;
  }
}

.cost-table {
  border-top: 1px solid #eef1f5;
}

.cost-table-header,
.cost-table-row,
.cost-table-total {
  display: grid;
  grid-template-columns: 1.1fr 1.25fr 0.95fr;
  gap: 12px;
  align-items: center;
  padding: 14px 16px;
}

.cost-table-header {
  background: #f4f7fc;
  color: #7c8593;
  font-size: 13px;
  font-weight: 600;
}

.cost-table-row {
  border-bottom: 1px solid #eef1f5;
  font-size: 14px;
}

.cost-table-name {
  color: $text-color-primary;
  font-weight: 500;
}

.cost-table-detail {
  color: #6d7480;
  word-break: break-word;
}

.cost-table-amount {
  color: #8d929a;
  font-weight: 600;
  text-align: right;
}

.cost-table-total {
  grid-template-columns: 1fr auto;
  border-bottom: 1px solid #eef1f5;
  font-size: 16px;

  span {
    color: $text-color-primary;
    font-weight: 600;
  }

  strong {
    color: #ff3b30;
    font-size: 28px;
    line-height: 1;
  }
}
</style>
