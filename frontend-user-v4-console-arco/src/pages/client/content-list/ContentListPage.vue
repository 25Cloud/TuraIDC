<template>
  <section class="content-list-page">
    <header class="client-page-heading">
      <h1>{{ config.pageTitle }}</h1>
    </header>
    <div class="content-list-layout">
      <main class="content-main">
        <section class="content-intro">
          <div class="hero-copy">
            <p>{{ config.heroDescription }}</p>
            <div class="hero-keywords">
              <span>{{ $t('content.hotSearchLabel') }}</span>
              <a-button
                v-for="item in heroKeywords"
                :key="item"
                type="outline"
                size="small"
                @click="applyKeyword(item)"
              >
                {{ item }}
              </a-button>
            </div>
          </div>
          <a-input
            v-model="keyword"
            :input-attrs="{ 'aria-label': config.searchPlaceholder }"
            allow-clear
            :placeholder="config.searchPlaceholder"
            @press-enter="submitSearch"
            @clear="submitSearch"
          >
            <template #suffix><search-icon /></template>
          </a-input>
        </section>

        <a-card class="content-card category-card" :bordered="false">
          <a-space wrap>
            <a-button :type="activeCategoryId === 0 ? 'primary' : 'secondary'" @click="selectCategory(0)">
              {{ config.allCategoryLabel }}
            </a-button>
            <a-button
              v-for="item in categories"
              :key="item.id"
              :type="activeCategoryId === Number(item.id) ? 'primary' : 'secondary'"
              @click="selectCategory(item.id)"
            >
              {{ item.name }}
            </a-button>
          </a-space>
        </a-card>

        <a-card class="content-card list-card" :bordered="false">
          <template v-if="isNotice && unreadCount > 0" #extra>
            <a-button type="text" @click="handleMarkAllRead">{{
              $t('content.list.markAllRead', { count: unreadCount })
            }}</a-button>
          </template>
          <data-state
            :loading-text="$t('shared.state.loading')"
            :empty-text="$t('shared.state.empty')"
            :loading="loading"
            :empty="!articleList.length"
            :description="config.emptyText"
            :error="!!listError"
            :error-text="$t('common.loadFailed')"
            :error-detail="listError"
            :retry-text="$t('common.retry')"
            @retry="reload"
          >
            <article v-for="item in articleList" :key="item.id" class="article-row">
              <div class="article-row__head">
                <router-link class="article-row__title" :to="buildDetailRoute(item)">{{ item.title }}</router-link>
                <a-tag v-if="Number(item.is_pinned) === 1" color="red">{{ $t('content.list.pinned') }}</a-tag>
              </div>
              <p v-if="item.excerpt">{{ item.excerpt }}</p>
              <div class="article-row__meta">
                <span>{{ item.category_name || currentCategoryLabel }}</span>
                <span>{{ item.publish_at || item.created_at || '--' }}</span>
                <span>{{ $t('content.list.views', { count: item.view_count || 0 }) }}</span>
              </div>
            </article>
          </data-state>
        </a-card>

        <div v-if="total > pageSize" class="content-pagination">
          <a-pagination v-model:current="page" :page-size="pageSize" :total="total" show-total @change="updatePage" />
        </div>
      </main>

      <aside class="content-sidebar">
        <a-card class="content-card" :bordered="false">
          <template #title>{{ config.hotTitle }}</template>
          <div v-if="hotArticles.length" class="rank-list">
            <router-link
              v-for="(item, index) in hotArticles"
              :key="item.id"
              :to="buildDetailRoute(item)"
              class="rank-row"
            >
              <span>{{ index + 1 }}</span>
              <strong>{{ item.title }}</strong>
            </router-link>
          </div>
          <a-empty v-else :description="$t('content.list.empty')" />
        </a-card>

        <a-card class="content-card" :bordered="false">
          <template #title>{{ config.secondaryTitle }}</template>
          <div v-if="recentArticles.length" class="recent-list">
            <router-link v-for="item in recentArticles" :key="item.id" :to="buildDetailRoute(item)" class="recent-row">
              <strong>{{ item.title }}</strong>
              <span>{{ item.publish_at || item.created_at || '--' }}</span>
            </router-link>
          </div>
          <a-empty v-else :description="$t('content.list.empty')" />
        </a-card>
      </aside>
    </div>
  </section>
</template>
<script setup lang="ts">
import { IconSearch as SearchIcon } from '@arco-design/web-vue/es/icon';

import DataState from '@/components/state/DataState.vue';
import { useContentList } from '@/domains/content/useContent';
import { useNoticeReadStatus } from '@/domains/content/useNoticeReadStatus';

const props = defineProps<{
  contentType: 'notice' | 'help';
}>();

const {
  config,
  loading,
  listError,
  reload,
  categories,
  articleList,
  hotArticles,
  recentArticles,
  keyword,
  page,
  pageSize,
  total,
  activeCategoryId,
  heroKeywords,
  currentCategoryLabel,
  selectCategory,
  updatePage,
  submitSearch,
  applyKeyword,
  buildDetailRoute,
} = useContentList(props.contentType);

const { unreadCount, markAllRead, fetchUnreadCount } = useNoticeReadStatus();
const isNotice = props.contentType === 'notice';

async function handleMarkAllRead() {
  await markAllRead();
  await fetchUnreadCount(true);
}
</script>
<style scoped lang="less">
.content-list-page {
  display: flex;
  flex-direction: column;
  gap: var(--fs-content-inset);
}

.content-list-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(18rem, 24%);
  gap: 16px;
  align-items: start;
}

.content-main,
.content-sidebar {
  display: flex;
  flex-direction: column;
  gap: 16px;
  min-width: 0;
}

// 分类按钮组统一收敛宽度：「全部分类」与各分类名长度差异很大，
// 不设下限时会随文字参差不齐。宽度基准与管理端商品页的分类按钮组一致。
.category-card .arco-btn {
  min-width: 96px;
}

.content-intro {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding-bottom: 16px;
  border-bottom: thin solid var(--color-border-2);
}

.hero-copy {
  p {
    margin: 0;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 22px;
  }
}

.hero-keywords {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 16px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.article-row {
  padding: 24px 0;
  border-bottom: thin solid var(--color-border-2);

  &:first-child {
    padding-top: 0;
  }

  &:last-child {
    border-bottom: 0;
  }

  p {
    margin: 12px 0 0;
    color: var(--color-text-2);
    font-size: 14px;
    line-height: 22px;
  }
}

.article-row__head {
  display: flex;
  flex-wrap: wrap;
  gap: 12px;
  align-items: center;
}

.article-row__title {
  color: var(--color-text-1);
  font-size: 20px;
  line-height: 1.5;
  font-weight: 600;
  text-decoration: none;

  &:hover {
    color: rgb(var(--primary-6));
  }
}

.article-row__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 16px;
  margin-top: 12px;
  color: var(--color-text-2);
  font-size: 12px;
  line-height: 1.5;
}

.rank-list,
.recent-list {
  display: flex;
  flex-direction: column;
}

.rank-row,
.recent-row {
  display: flex;
  gap: 12px;
  align-items: center;
  min-height: 56px;
  color: var(--color-text-1);
  text-decoration: none;
  border-bottom: thin solid var(--color-border-2);

  &:last-child {
    border-bottom: 0;
  }

  &:hover {
    color: rgb(var(--primary-6));
  }
}

.rank-row {
  span {
    width: 1.5rem;
    color: rgb(var(--primary-6));
    font-size: 16px;
    text-align: center;
  }

  strong {
    flex: 1;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.recent-row {
  flex-direction: column;
  align-items: flex-start;
  justify-content: center;
  padding: 8px 0;

  strong,
  span {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    max-width: 100%;
  }

  span {
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 1.5;
  }
}

.content-pagination {
  display: flex;
  justify-content: flex-end;
}

@media (width <= 72rem) {
  .content-list-layout {
    grid-template-columns: 1fr;
  }

  .content-sidebar {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (width < 48rem) {
  .content-sidebar {
    grid-template-columns: 1fr;
  }
}
</style>
