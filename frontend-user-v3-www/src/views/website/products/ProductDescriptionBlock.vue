<template>
  <!--
    商品描述的唯一渲染点：选购页卡片、列表式「商品介绍」、移动端商品介绍抽屉
    共用这一份，保证同一商品在哪都是同一段描述、同一套排版。
    html 入库前已过 RichHtmlSanitizer 白名单消毒（见 ProductCardGrid 的调用注释）。
  -->
  <!-- eslint-disable vue/no-v-html -- 描述入库前已过 RichHtmlSanitizer 白名单消毒 -->
  <div
    class="desc-block"
    :class="{ 'desc-block--compact': compact }"
    v-html="html"
  />
  <!-- eslint-enable vue/no-v-html -->
</template>
<script setup>
defineOptions({ name: "WebsiteProductDescriptionBlock" });

defineProps({
  /** 已消毒的富文本片段（商品 description_html） */
  html: { type: String, default: "" },
  /** 卡片里用紧凑字号；列表式商品介绍用正文字号 */
  compact: { type: Boolean, default: false },
});
</script>
<style scoped lang="scss">
.desc-block {
  font-size: 13px;
  line-height: 1.7;
  color: $text-color-secondary;
  word-break: break-word;

  &--compact {
    font-size: 12.5px;
  }

  /* 上游/自动生成的描述是「键: 值」清单：一行一项，不并排挤成两列。
     这里刻意不做成圆点列表——卡片宽度有限，圆点会让右侧的值参差不齐。 */
  :deep(ul) {
    display: grid;
    grid-template-columns: 1fr;
    gap: 6px;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  :deep(li) {
    min-width: 0;
    padding: 5px 8px;
    border: 1px solid $divider-color;
    border-radius: 4px;
    background: $bg-color-soft;
    color: $text-color-secondary;
    font-size: 12px;
    line-height: 1.5;
    overflow-wrap: anywhere;
    white-space: normal;
  }

  /* 有序列表在描述里少见，但出现时序号必须还在（全局 reset 清了 list-style） */
  :deep(ol) {
    margin: 0;
    padding-left: 16px;
    list-style: decimal;
  }

  :deep(ol li) {
    padding: 0;
    border: 0;
    background: none;
  }

  :deep(p) {
    margin: 0 0 4px;
  }

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4) {
    margin: 0 0 4px;
    font-size: 13px;
    font-weight: 600;
  }

  :deep(table) {
    width: 100%;
    border-collapse: collapse;
  }

  :deep(td),
  :deep(th) {
    padding: 2px 4px;
    border: 1px solid $divider-color;
  }

  :deep(img) {
    max-width: 100%;
    height: auto;
  }
}
</style>
