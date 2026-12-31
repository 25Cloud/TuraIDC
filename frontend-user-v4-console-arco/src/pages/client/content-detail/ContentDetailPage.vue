<template>
  <section class="content-detail-page">
    <div class="reader-breadcrumb">
      <router-link :to="backToListRoute">{{ config.pageTitle }}</router-link>
      <chevron-right-icon />
      <span>{{ currentCategoryName }}</span>
      <chevron-right-icon />
      <strong>{{ currentArticle?.title || config.detailTitle }}</strong>
    </div>

    <div class="reader-layout">
      <main class="reader-main">
        <a-card class="reader-card" :bordered="false">
          <data-state
            :loading-text="$t('shared.state.loading')"
            :empty-text="$t('shared.state.empty')"
            :loading="loading"
            :empty="!currentArticle"
            :description="config.emptyText"
            :error="!!listError"
            :error-text="$t('common.loadFailed')"
            :error-detail="listError"
            :retry-text="$t('common.retry')"
            @retry="reload"
          >
            <article id="article-top" class="reader-article">
              <header class="reader-header">
                <h1>{{ currentArticle?.title || config.detailTitle }}</h1>
                <div v-if="currentArticle" class="reader-meta">
                  <span>{{ $t('content.article.publisher', { name: currentPublisher }) }}</span>
                  <span>{{ timeLabel }}：{{ currentPublishTime }}</span>
                  <span>{{ $t('content.article.viewCount', { count: currentArticle.view_count || 0 }) }}</span>
                </div>
              </header>

              <a-divider v-if="currentArticle" />
              <!-- articleContentHtml 由 renderMarkdown() 产出，最后一步是 sanitizeRenderedHtml()
                   （shared/htmlSanitizer.js 的 DOM 白名单：标签、属性、URL 协议三层），
                   且渲染器重写了 validateLink 拦掉 javascript:/vbscript:/data: 协议。 -->
              <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
              <div ref="contentRef" class="reader-content" v-html="articleContentHtml"></div>
            </article>
          </data-state>
        </a-card>
      </main>

      <aside class="reader-sidebar">
        <a-card class="reader-card" :bordered="false">
          <template #title>{{ config.categoryTitle }}</template>
          <div class="category-list">
            <a-button
              v-for="item in categories"
              :key="item.id"
              :type="Number(item.id) === Number(currentCategoryId) ? 'primary' : 'secondary'"
              long
              @click="goCategoryList(item.id)"
            >
              {{ item.name }}
            </a-button>
          </div>
        </a-card>

        <a-card class="reader-card" :bordered="false">
          <template #title>{{ $t('content.article.toc') }}</template>
          <button
            v-for="item in tocItems"
            :key="item.id"
            type="button"
            class="toc-row"
            @click="scrollToAnchor(item.id)"
          >
            {{ item.label }}
          </button>
        </a-card>
      </aside>
    </div>
  </section>
</template>
<script setup lang="ts">
import { IconRight as ChevronRightIcon } from '@arco-design/web-vue/es/icon';

import DataState from '@/components/state/DataState.vue';
import { useContentDetail } from '@/domains/content/useContent';

const props = defineProps<{
  contentType: 'notice' | 'help';
}>();

const {
  config,
  loading,
  listError,
  reload,
  categories,
  currentArticle,
  currentCategoryId,
  tocItems,
  contentRef,
  backToListRoute,
  timeLabel,
  currentCategoryName,
  currentPublisher,
  currentPublishTime,
  articleContentHtml,
  goCategoryList,
  scrollToAnchor,
} = useContentDetail(props.contentType);
</script>
<style scoped lang="less">
.content-detail-page {
  display: flex;
  flex-direction: column;
  gap: 16px;
  // padding 由 Starter 布局层统一提供
}

.reader-breadcrumb {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;

  a {
    color: var(--color-text-2);
    text-decoration: none;
  }

  strong {
    color: var(--color-text-1);
    font-weight: 500;
  }
}

.reader-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(18rem, 24%);
  gap: 16px;
  align-items: start;
}

.reader-header {
  h1 {
    margin: 0;
    color: var(--color-text-1);
    font-size: 28px;
    line-height: 1.5;
    line-height: 36px;
  }
}

.reader-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  margin-top: 16px;
  padding: 8px 16px;
  color: var(--color-text-2);
  background: var(--color-primary-light-1);
  border: thin solid var(--color-primary-light-2);
  border-radius: var(--border-radius-medium);
  font-size: 12px;
  line-height: 1.5;
}

.reader-content {
  color: var(--color-text-1);
  font-size: 14px;
  line-height: 1.5;
  line-height: 24px;
  overflow-wrap: break-word;

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4) {
    margin: 24px 0 12px;
    color: var(--color-text-1);
    font-weight: 600;
  }

  :deep(p),
  :deep(ul),
  :deep(ol),
  :deep(pre),
  :deep(blockquote),
  :deep(table) {
    margin: 0 0 16px;
  }

  /*
   * style/reset.less 把 ul/dl/li 的 list-style 统一清成 none（布局列表要用），
   * 正文链接过来的富文本会跟着丢符号——公告里写的「1. 维护时间」在控制台只剩缩进。
   * 公告/帮助/站内信公告弹窗共用同一份 markdown 产出，任何一处新增正文容器
   * 都要照着补这段。
   */
  :deep(ul),
  :deep(ol) {
    padding-left: 1.7em;
  }

  :deep(ul) {
    list-style: disc;
  }

  :deep(ol) {
    list-style: decimal;
  }

  :deep(ul ul) {
    list-style: circle;
  }

  :deep(ol ol) {
    list-style: lower-alpha;
  }

  :deep(li) {
    margin-bottom: 8px;
    /* reset 在 li 上直接写了 list-style: none，只改 ol/ul 盖不回来 */
    list-style: inherit;
  }

  /* 松散列表的 li > p 会被段落间距撑开，收紧到项间距 */
  :deep(li > p) {
    margin-bottom: 8px;
  }

  :deep(li > p:last-child) {
    margin-bottom: 0;
  }

  :deep(li > ul),
  :deep(li > ol) {
    margin-bottom: 0;
  }

  :deep(a) {
    color: rgb(var(--primary-6));
  }

  :deep(pre),
  :deep(code),
  :deep(blockquote),
  :deep(th) {
    background: var(--color-fill-2);
  }

  :deep(pre) {
    padding: 16px 16px;
    overflow-x: auto;
  }

  :deep(code) {
    padding: 4px 4px;
    border-radius: var(--border-radius-small);
  }

  :deep(blockquote) {
    padding: 8px 16px;
    border-left: 16px solid rgb(var(--primary-6));
  }

  :deep(table) {
    width: 100%;
    border-collapse: collapse;
  }

  :deep(th),
  :deep(td) {
    padding: 8px 8px;
    border: thin solid var(--color-border-2);
    text-align: left;
  }

  :deep(img) {
    max-width: 100%;
    height: auto;
  }
}

.reader-sidebar {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.category-list {
  display: flex;
  flex-direction: column;
  gap: 12px;

  :deep(.arco-btn) {
    width: 100%;
    box-sizing: border-box;
  }

  :deep(.arco-btn + .arco-btn) {
    margin-left: 0;
  }
}

.toc-row {
  width: 100%;
  padding: 8px 0;
  color: var(--color-text-2);
  background: transparent;
  border: 0;
  border-bottom: thin solid var(--color-border-2);
  cursor: pointer;
  font-size: 12px;
  line-height: 1.5;
  text-align: left;

  &:hover {
    color: rgb(var(--primary-6));
  }
}

@media (width <= 72rem) {
  .reader-layout {
    grid-template-columns: 1fr;
  }
}

@media (width < 48rem) {
  .content-detail-page {
    padding: 16px 8px;
  }
}
</style>
