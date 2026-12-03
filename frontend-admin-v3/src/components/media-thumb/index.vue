<template>
  <span class="media-thumb" :class="{ 'media-thumb--missing': missing }">
    <video
      v-if="isVideo && !missing"
      class="media-thumb__asset"
      :src="src"
      muted
      preload="metadata"
      playsinline
      @error="markMissing"
    ></video>
    <img
      v-else-if="!missing"
      class="media-thumb__asset"
      :src="src"
      :alt="alt || ''"
      loading="lazy"
      @error="markMissing"
    />
    <!-- 记录在库、文件却不在磁盘上（历史迁移遗留）：显示占位，不让浏览器画出裂图 -->
    <span v-else class="media-thumb__missing">{{ t('content.mediaLibrary.fileMissing') }}</span>
  </span>
</template>
<script setup lang="ts">
/**
 * 媒体库预览缩略图（图片 / 视频统一入口）。
 *
 * 背景：media_files 里有历史记录指向的文件在磁盘上已经不存在，接口照旧返回 URL，
 * 前端直接 `<img :src>` 就是一片裂图，管理员分不清「加载慢」和「文件没了」。
 * 这里在 error 时换成「文件缺失」占位，并且一旦坏掉就不再重试加载。
 */
import { ref, watch } from 'vue';

import { t } from '@/locales';

const props = withDefaults(
  defineProps<{
    /** 媒体文件地址 */
    src: string;
    alt?: string;
    /** 是否按视频渲染 */
    isVideo?: boolean;
  }>(),
  { alt: '', isVideo: false },
);

const missing = ref(false);

// 换文件（同位置复用组件）时重置，否则上一张的失败状态会带到下一张
watch(
  () => props.src,
  () => {
    missing.value = false;
  },
);

function markMissing() {
  missing.value = true;
}
</script>
<style lang="less" scoped>
.media-thumb {
  display: flex;
  align-items: center;
  justify-content: center;
  overflow: hidden;
  width: 100%;
  height: 100%;
  background: var(--td-bg-color-secondarycontainer);
  color: var(--td-text-color-placeholder);
  font-size: 12px;
  line-height: 1.4;
  text-align: center;
}

.media-thumb__asset {
  display: block;
  width: 100%;
  height: 100%;
  object-fit: cover;
}

.media-thumb__missing {
  padding: 0 4px;
}
</style>
