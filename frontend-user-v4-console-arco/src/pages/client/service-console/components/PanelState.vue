<!--
  控制台数据面板的「加载中 / 加载失败 / 真的为空 / 有数据」四态容器。

  保留首次加载骨架与后台刷新内容，错误、上游不支持和空数据分别呈现。
  使用 Arco 原语，不让请求失败落入普通空态。
-->
<template>
  <div class="panel-state" :class="{ 'is-refreshing': showRefreshDim }">
    <!-- 首次加载：整块遮罩 + 骨架占位。
         空白且无提示最容易被当成「没有数据」，必须占住版面并说明正在取数。 -->
    <div v-if="isFirstLoading" class="panel-state__mask" role="status" aria-live="polite">
      <a-skeleton class="panel-state__skeleton" :loading="true" :animation="true">
        <a-skeleton-line :rows="Math.max(1, skeleton)" />
      </a-skeleton>
      <div class="panel-state__mask-overlay">
        <span class="panel-state__spinner" aria-hidden="true"></span>
        <p class="panel-state__mask-text">{{ $t('serviceConsole.panelState.loading') }}</p>
        <p class="panel-state__mask-hint">{{ $t('serviceConsole.panelState.loadingHint') }}</p>
      </div>
    </div>

    <!-- 加载失败：红色错误块 + 重试按钮，与空态在底色和操作上彻底分开 -->
    <div v-else-if="errorText" class="panel-state__error" role="alert">
      <error-circle-filled-icon class="panel-state__error-icon" />
      <p class="panel-state__error-title">{{ $t('serviceConsole.panelState.errorTitle') }}</p>
      <p class="panel-state__error-message">{{ errorText || $t('serviceConsole.panelState.errorDefault') }}</p>
      <p class="panel-state__error-hint">{{ $t('serviceConsole.panelState.errorHint') }}</p>
      <a-button type="outline" @click="emit('retry')">
        {{ $t('serviceConsole.panelState.retry') }}
      </a-button>
    </div>

    <!-- 上游明确声明不支持该能力：说清原因，避免被误读成加载坏了 -->
    <a-empty v-else-if="unsupported" :description="unsupportedText || $t('serviceConsole.panelState.emptyDefault')" />

    <!-- 真的为空：给下一步引导，而不是一片空白 -->
    <a-empty v-else-if="empty" :description="emptyText || $t('serviceConsole.panelState.emptyDefault')" />

    <slot v-else />
  </div>
</template>
<script setup lang="ts">
import { IconExclamationCircleFill as ErrorCircleFilledIcon } from '@arco-design/web-vue/es/icon';
import { computed } from 'vue';

/** 骨架行数：列表型面板给 4 行，卡片型面板给 2-3 行，避免占位高度与真实内容差太多 */
const props = withDefaults(
  defineProps<{
    /** 请求进行中 */
    loading?: boolean;
    /** 是否已经拿到过一份有效数据。决定是「整块遮罩」还是「保留内容 + 刷新按钮转圈」 */
    loaded?: boolean;
    /** 错误文案，空串表示没有错误 */
    error?: string;
    /** 已加载成功但没有任何条目 */
    empty?: boolean;
    /** 上游明确不支持该能力 */
    unsupported?: boolean;
    emptyText?: string;
    unsupportedText?: string;
    /** 骨架行数 */
    skeleton?: number;
  }>(),
  {
    loading: false,
    loaded: false,
    error: '',
    empty: false,
    unsupported: false,
    emptyText: '',
    unsupportedText: '',
    skeleton: 4,
  },
);

const emit = defineEmits<{ retry: [] }>();

/**
 * 只在「还没拿到过数据」时盖整块遮罩。
 * 已经加载过一次后的再次请求属于后台刷新，内容留着 + 刷新按钮转圈即可，
 * 整块遮罩会把用户正在看的内容闪掉。
 */
const isFirstLoading = computed(() => props.loading && !props.loaded);

/** 后台刷新：轻微降透明度，明确「正在更新」，但不遮挡操作 */
const showRefreshDim = computed(() => props.loading && props.loaded);

const errorText = computed(() => String(props.error || '').trim());
</script>
