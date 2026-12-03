<!--
  列表/面板的四态容器：加载中 / 加载失败 / 真的为空 / 有数据。

  之前只有 loading / empty 两态，接口失败时列表必然为空，页面只会显示「暂无数据」——
  用户分不清「本来就没有」和「加载失败」，也没有重试入口。错误态因此单独成态，
  并且优先级高于空态：失败时永远渲染错误块，不会落成空态。

  文案一律由调用方传入（各端都有 $t），这里不写 $t：
  本组件会被三端的 tsconfig 各自类型检查，shared 目录里没有 vue-i18n 的全局属性增强。
  重试按钮用原生 button + TDesign 设计变量着色，不依赖任何端的组件自动注册。
-->
<template>
  <div class="data-state">
    <LoadingState v-if="loading" :text="loadingText" compact />
    <div v-else-if="error" class="data-state__error" role="alert">
      <p class="data-state__error-title">{{ errorText || '加载失败，请稍后重试' }}</p>
      <p v-if="detailText" class="data-state__error-detail">{{ detailText }}</p>
      <button class="data-state__retry" type="button" @click="emit('retry')">
        {{ retryText || '重新加载' }}
      </button>
    </div>
    <t-empty v-else-if="empty" :description="description || emptyText" />
    <slot v-else />
  </div>
</template>

<script setup lang="ts">
import { computed } from 'vue';

import LoadingState from './LoadingState.vue';

const props = withDefaults(
  defineProps<{
    loading?: boolean;
    empty?: boolean;
    description?: string;
    loadingText?: string;
    emptyText?: string;
    /** 请求失败。优先级高于 empty：失败时列表一定是空的，不能落成「暂无数据」 */
    error?: boolean;
    /** 错误主文案，调用方传 $t('common.loadFailed') 之类 */
    errorText?: string;
    /** 具体失败原因（后端 message / 拦截器归一化后的提示），为空则不显示 */
    errorDetail?: string;
    /** 重试按钮文案 */
    retryText?: string;
  }>(),
  {
    loading: false,
    empty: false,
    description: '',
    loadingText: '加载中',
    emptyText: '暂无数据',
    error: false,
    errorText: '',
    errorDetail: '',
    retryText: '',
  },
);

const emit = defineEmits<{ retry: [] }>();

/** 主文案与原因重复时只显示一条，避免「加载失败 / 加载失败」叠两行 */
const detailText = computed(() => {
  const detail = String(props.errorDetail || '').trim();
  const title = String(props.errorText || '').trim();
  return detail && detail !== title ? detail : '';
});
</script>

<style scoped>
.data-state__error {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 12px;
  padding: 32px 16px;
  text-align: center;
}

.data-state__error-title {
  margin: 0;
  color: var(--td-error-color, #d54941);
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
}

.data-state__error-detail {
  margin: 0;
  max-width: 32rem;
  color: var(--td-text-color-placeholder, #888);
  font-size: 12px;
  line-height: 20px;
  word-break: break-all;
}

.data-state__retry {
  padding: 0 16px;
  height: 32px;
  border: 1px solid var(--td-brand-color, #0052d9);
  border-radius: var(--td-radius-default, 3px);
  background: transparent;
  color: var(--td-brand-color, #0052d9);
  font-size: 14px;
  line-height: 30px;
  cursor: pointer;
  transition:
    background-color 0.2s ease,
    color 0.2s ease;
}

.data-state__retry:hover {
  background: var(--td-brand-color-light, #ecf2fe);
}

.data-state__retry:focus-visible {
  outline: 2px solid var(--td-brand-color, #0052d9);
  outline-offset: 2px;
}
</style>