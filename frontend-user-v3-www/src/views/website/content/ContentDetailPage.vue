<template>
  <div class="content-reader-page">
    <div class="reader-breadcrumb" :aria-busy="loading ? 'true' : 'false'">
      <template v-if="loading">
        <SkeletonBlock :width="64" :height="13" />
        <el-icon><ArrowRight /></el-icon>
        <SkeletonBlock :width="72" :height="13" />
        <el-icon><ArrowRight /></el-icon>
        <SkeletonBlock :width="180" :height="13" />
      </template>
      <template v-else>
        <router-link class="reader-breadcrumb__link" :to="backToListRoute">
          {{ config.pageTitle }}
        </router-link>
        <el-icon><ArrowRight /></el-icon>
        <router-link
          v-if="currentCategoryId"
          class="reader-breadcrumb__link"
          :to="categoryListRoute"
        >
          {{ currentCategoryName }}
        </router-link>
        <span v-else class="reader-breadcrumb__text">{{
          currentCategoryName
        }}</span>
        <el-icon><ArrowRight /></el-icon>
        <span class="reader-breadcrumb__current">
          {{ currentArticle?.title || config.detailTitle }}
        </span>
      </template>
    </div>

    <div class="reader-layout" :aria-busy="loading ? 'true' : 'false'">
      <section class="reader-main">
        <!-- 详情接口未返回时用正文骨架占位：标题/元信息/段落与真实文章同尺寸，
             不再整块盖遮罩 spinner -->
        <article
          v-if="loading"
          class="reader-article reader-article--skeleton"
          aria-hidden="true"
        >
          <SkeletonBlock :width="'min(420px, 72%)'" :height="30" />
          <div class="reader-skeleton__meta">
            <SkeletonBlock :width="110" :height="12" />
            <SkeletonBlock :width="150" :height="12" />
            <SkeletonBlock :width="86" :height="12" />
          </div>
          <SkeletonBlock :height="1" :radius="0" />
          <div class="reader-skeleton__body">
            <template v-for="line in 14" :key="`reader-line-${line}`">
              <SkeletonBlock
                :width="readerLineWidths[(line - 1) % readerLineWidths.length]"
                :height="15"
              />
              <span
                v-if="line % 5 === 0 && line !== 14"
                class="reader-skeleton__gap"
              />
            </template>
          </div>
        </article>

        <article v-else id="article-top" class="reader-article">
          <header class="reader-article__header">
            <h1>{{ currentArticle?.title || config.detailTitle }}</h1>
            <div v-if="currentArticle" class="reader-meta">
              <span
                >{{ $t("content.article.publisher")
                }}{{ currentPublisher }}</span
              >
              <span>{{ timeLabel }}：{{ currentPublishTime }}</span>
              <span
                >{{ $t("content.article.views")
                }}{{ currentArticle.view_count || 0 }}</span
              >
            </div>
          </header>

          <div v-if="errorText && !loading" class="reader-error-block">
            <el-alert
              :title="errorText"
              type="error"
              show-icon
              :closable="false"
              class="reader-error"
            />
            <el-button
              class="reader-error__retry"
              type="primary"
              plain
              @click="syncPage"
              >{{ $t("content.detail.retry") }}</el-button
            >
          </div>

          <template v-else-if="currentArticle">
            <el-divider />

            <!-- articleContentHtml 由 renderMarkdown() 产出，最后一步是 sanitizeRenderedHtml()
                 （shared/htmlSanitizer.js 的 DOM 白名单：标签、属性、URL 协议三层），
                 且渲染器重写了 validateLink 拦掉 javascript:/vbscript:/data: 协议。 -->
            <!-- eslint-disable vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
            <div
              ref="contentRef"
              class="reader-content"
              v-html="articleContentHtml"
            />
            <!-- eslint-enable vue/no-v-html -->
          </template>

          <el-empty
            v-else-if="!loading"
            :description="config.emptyText"
            class="reader-empty"
          />
        </article>
      </section>

      <aside class="reader-sidebar">
        <section class="sidebar-card">
          <div class="sidebar-card__title">{{ config.categoryTitle }}</div>
          <div v-if="loading" class="sidebar-skeleton" aria-hidden="true">
            <SkeletonBlock
              v-for="index in 5"
              :key="`detail-category-skeleton-${index}`"
              :width="`${64 + ((index * 7) % 26)}%`"
              :height="13"
            />
          </div>
          <div v-else class="category-list">
            <button
              v-for="item in categories"
              :key="item.id"
              type="button"
              class="category-item"
              :class="{ 'is-active': currentCategoryId === item.id }"
              :aria-current="currentCategoryId === item.id ? 'page' : undefined"
              :aria-label="
                $t('content.article.categoryCount', {
                  name: item.name,
                  count: item.articles_count || 0,
                })
              "
              @click="goCategoryList(item.id)"
            >
              <span class="category-item__name">{{ item.name }}</span>
              <span class="category-item__count">{{
                item.articles_count || 0
              }}</span>
            </button>
          </div>
        </section>

        <section v-if="tocItems.length > 1" class="sidebar-card">
          <div class="sidebar-card__title">
            {{ $t("content.detail.tableOfContents") }}
          </div>
          <div class="toc-list">
            <button
              v-for="item in tocItems"
              :key="item.id"
              type="button"
              class="toc-item"
              :class="[`level-${item.level}`]"
              :aria-label="$t('content.detail.jumpTo', { name: item.label })"
              @click="scrollToAnchor(item.id)"
            >
              {{ item.label }}
            </button>
          </div>
        </section>
      </aside>
    </div>
  </div>
</template>

<script setup>
import { computed, nextTick, ref, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import { ArrowRight } from "@element-plus/icons-vue";
import siteApi from "@/api/site";
import SkeletonBlock from "@/components/common/SkeletonBlock.vue";
import { renderMarkdown } from "@/utils/markdown";
import { updatePageMeta } from "@/utils/pageMeta";
import { rewriteApiAssetUrlsInHtml } from "@/utils/apiAssetUrl";
import { getContentConfig } from "./contentConfig";
import { t } from "@/locales";

// ---- 模块级分类缓存 ----
const overviewCache = new Map();
const OVERVIEW_CACHE_TTL = 5 * 60 * 1000; // 5 分钟

function getCachedOverview(cacheKey) {
  const entry = overviewCache.get(cacheKey);
  if (entry && Date.now() - entry.ts < OVERVIEW_CACHE_TTL) {
    return entry.data;
  }
  overviewCache.delete(cacheKey);
  return null;
}

function setCachedOverview(cacheKey, data) {
  overviewCache.set(cacheKey, { data, ts: Date.now() });
}

// ---- 工具函数 ----

function sanitizeMarkdownSource(content) {
  if (!content) return "";
  return String(content)
    .replace(/\*\*\s*(<[^>]+>)/g, "$1")
    .replace(/(<\/[^>]+>)\s*\*\*/g, "$1");
}

const props = defineProps({
  contentType: {
    type: String,
    required: true,
  },
  scope: {
    type: String,
    default: "client",
  },
});

const route = useRoute();
const router = useRouter();
const apiBaseUrl = String(import.meta.env.VITE_API_BASE_URL || "");
const api = computed(() => siteApi);
const config = computed(() => getContentConfig(props.contentType, props.scope));

const loading = ref(false);
const errorText = ref("");
const categories = ref([]);
const currentArticle = ref(null);
const currentCategoryId = ref(null);
const tocItems = ref([
  { id: "article-top", label: t("content.detail.fullText"), level: 1 },
]);
const contentRef = ref(null);
// 正文骨架的段落宽度：固定一组自然宽度，避免骨架换真实正文时高度骤变
const readerLineWidths = [
  "100%",
  "96%",
  "88%",
  "100%",
  "72%",
  "94%",
  "100%",
  "64%",
];

const backToListRoute = computed(() => {
  const query = {};
  if (route.query.category) query.category = route.query.category;
  if (route.query.keyword) query.keyword = route.query.keyword;
  if (route.query.page) query.page = route.query.page;
  return {
    path: config.value.routeBasePath,
    query: Object.keys(query).length ? query : undefined,
  };
});

const categoryListRoute = computed(() => {
  if (!currentCategoryId.value) return backToListRoute.value;
  return {
    path: config.value.routeBasePath,
    query: { category: currentCategoryId.value },
  };
});

const timeLabel = computed(() =>
  props.contentType === "help"
    ? t("content.detail.updatedAt")
    : t("content.detail.publishedAt"),
);

const currentCategoryName = computed(() => {
  const matched = categories.value.find(
    (item) => item.id === currentCategoryId.value,
  );
  return (
    matched?.name ||
    currentArticle.value?.category_name ||
    t("layout.navContent.uncategorized")
  );
});

const currentPublisher = computed(
  () =>
    currentArticle.value?.creator?.nickname ||
    currentArticle.value?.creator?.username ||
    currentArticle.value?.operator ||
    t("content.article.officialSupport"),
);

/**
 * 发布时间遵循站长在后台配置的 publish_at：
 * - 后台「选已发布 + 填发布时间」时后端保留该值（早于当前也不会改写），
 *   留空才由后端落 now()；
 * - 不能用 updated_at 优先：编辑一次正文就把发布时间挪到编辑时刻，
 *   站长配置的时间等于白填（本站曾长期如此）。
 * 兜底顺序：publish_at → last_published_at → created_at。
 */
const currentPublishTime = computed(
  () =>
    currentArticle.value?.publish_at ||
    currentArticle.value?.last_published_at ||
    currentArticle.value?.created_at ||
    "--",
);

const articleContentHtml = computed(() => {
  const source = sanitizeMarkdownSource(currentArticle.value?.content || "");
  const rendered = renderMarkdown(source, {
    imageAltFallback:
      currentArticle.value?.title ||
      config.value.detailTitle ||
      t("content.article.figureCaption"),
  });
  return rewriteApiAssetUrlsInHtml(rendered, apiBaseUrl);
});

function plainTextSummary(value, maxLength = 160) {
  return String(value || "")
    .replace(/```[\s\S]*?```/g, " ")
    .replace(/`[^`]*`/g, " ")
    .replace(/<[^>]+>/g, " ")
    .replace(/[>#*_\-[\]()!]/g, " ")
    .replace(/\s+/g, " ")
    .trim()
    .slice(0, maxLength);
}

function currentCanonicalUrl() {
  if (typeof window === "undefined") return "";
  // 与后端 SEO 渲染同源：优先用配置的公开站点域名，双域名部署下 canonical 不漂移
  return new URL(
    route.path,
    String(import.meta.env.VITE_PUBLIC_SITE_URL || window.location.origin),
  ).toString();
}

function syncArticleMeta(article) {
  if (!article) return;
  const title = String(article.title || config.value.detailTitle || "").trim();
  const description = plainTextSummary(
    article.summary ||
      article.excerpt ||
      article.content ||
      config.value.description,
  );
  updatePageMeta({
    title: `${title} - ${config.value.pageTitle}`,
    description,
    keywords: [article.category_name, title, config.value.pageTitle]
      .filter(Boolean)
      .join(","),
    canonical: currentCanonicalUrl(),
    structuredData: {
      "@context": "https://schema.org",
      "@type": "Article",
      headline: title,
      description,
      datePublished: article.publish_at || article.created_at || undefined,
      dateModified: article.updated_at || undefined,
    },
  });
}

async function loadOverview() {
  const cacheKey = config.value.overviewCategoryKey;
  const cached = getCachedOverview(cacheKey);
  if (cached) {
    categories.value = cached;
    return;
  }
  const res = await api.value.contentOverview();
  const data = res.data?.[cacheKey] || [];
  categories.value = data;
  setCachedOverview(cacheKey, data);
}

async function loadArticleDetail(articleId) {
  const res = await api.value[config.value.apiDetailMethod](articleId);
  currentArticle.value = res.data || null;
  currentCategoryId.value = Number(res.data?.category_id || 0) || null;
  syncArticleMeta(currentArticle.value);
}

async function syncPage() {
  loading.value = true;
  errorText.value = "";
  currentArticle.value = null;
  currentCategoryId.value = null;
  tocItems.value = [
    { id: "article-top", label: t("content.detail.fullText"), level: 1 },
  ];

  try {
    // 侧栏分类是辅助内容：读取失败不应把正常文章详情一起判成失败
    await Promise.all([
      loadOverview().catch(() => {}),
      loadArticleDetail(route.params.id),
    ]);
  } catch (error) {
    currentArticle.value = null;
    currentCategoryId.value = null;
    errorText.value =
      error?.response?.data?.message ||
      error?.message ||
      t("content.detail.loadFailed", {
        title: config.value.detailTitle,
      });
  } finally {
    loading.value = false;
  }
}

function goCategoryList(categoryId) {
  router.push({
    path: config.value.routeBasePath,
    query: {
      category: categoryId,
    },
  });
}

function scrollToAnchor(anchorId) {
  if (typeof document === "undefined") {
    return;
  }

  document.getElementById(anchorId)?.scrollIntoView({
    behavior: "smooth",
    block: "start",
  });
}

function buildToc() {
  const container = contentRef.value;

  if (!container) {
    tocItems.value = [
      { id: "article-top", label: t("content.detail.fullText"), level: 1 },
    ];
    return;
  }

  const headings = [...container.querySelectorAll("h1, h2, h3, h4")];
  const items = [
    { id: "article-top", label: t("content.detail.fullText"), level: 1 },
  ];

  headings.forEach((heading, index) => {
    const text = heading.textContent?.trim();

    if (!text) {
      return;
    }

    const id = `${props.contentType}-heading-${currentArticle.value?.id || "current"}-${index + 1}`;
    heading.id = id;
    items.push({
      id,
      label: text,
      level: Number.parseInt(heading.tagName.slice(1), 10) || 2,
    });
  });

  tocItems.value = items;
}

watch(
  () => route.params.id,
  () => {
    syncPage();
  },
  { immediate: true },
);

watch(
  () => articleContentHtml.value,
  async () => {
    await nextTick();
    buildToc();
  },
);
</script>

<style scoped lang="scss">
.content-reader-page {
  display: flex;
  flex-direction: column;
  gap: 16px;
  padding-top: 24px;
  /*
   * 与站点 .container 同口径（1200px 上限 + 左右各 24px 留白）。
   * 此处曾经没有任何宽度约束，靠 .site-main 的块级宽度撑满视口：
   * 1440px 屏幕上正文区 1434px、超宽屏（2560/3440）直接左右贴边，
   * 长文一行 3000+ 像素完全没法读。帮助中心复用同一组件，一并修好。
   */
  width: min(1200px, calc(100% - 48px));
  margin: 0 auto;
}

.reader-breadcrumb {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 8px;
  color: $text-color-placeholder;
  font-size: 13px;
  line-height: 1.5;

  .el-icon {
    color: $text-color-disabled;
    font-size: 12px;
  }
}

.reader-breadcrumb__link {
  color: $text-color-secondary;
  text-decoration: none;

  &:hover {
    color: $color-primary;
  }
}

.reader-breadcrumb__text {
  color: $text-color-secondary;
}

.reader-breadcrumb__current {
  color: $text-color-primary;
}

.reader-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr) 320px;
  gap: 20px;
  align-items: start;
}

.reader-error {
  margin-top: 18px;
}

.reader-error-block {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 12px;
}

.reader-error__retry {
  margin-top: 4px;
}

.reader-main {
  min-width: 0;
}

.reader-article,
.sidebar-card {
  border: 1px solid $border-color;
  background: $bg-color-card;
  box-shadow: $shadow-sm;
}

.reader-article {
  padding: 22px 20px 28px;
}

/* 正文骨架：沿用 .reader-article 的内边距，标题/元信息/段落与真实文章同尺寸 */
.reader-article--skeleton {
  display: flex;
  flex-direction: column;
}

.reader-skeleton__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 24px;
  margin: 18px 0;
  padding: 12px 14px;
  border: 1px solid $color-primary-border;
  background: $color-primary-soft;
}

.reader-skeleton__body {
  display: flex;
  flex-direction: column;
  gap: 14px;
  margin-top: 18px;
}

.reader-skeleton__gap {
  display: block;
  height: 14px;
}

/* 侧栏分类骨架：行距与 .category-item 的 padding 对齐 */
.sidebar-skeleton {
  display: grid;
  margin-top: 16px;
}

.sidebar-skeleton .tura-skeleton {
  margin: 12px 0;
}

.reader-article__header h1 {
  color: $text-color-primary;
  font-size: 24px;
  font-weight: 700;
  line-height: 1.35;
}

.reader-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 12px 24px;
  margin-top: 18px;
  padding: 12px 14px;
  border: 1px solid $color-primary-border;
  background: $color-primary-soft;
  color: $text-color-secondary;
  font-size: 13px;

  span {
    color: $text-color-primary;
    font-weight: 500;
  }
}

.reader-content {
  color: $text-color-primary;
  font-size: 15px;
  line-height: 2;
  word-break: break-word;

  :deep(h1),
  :deep(h2),
  :deep(h3),
  :deep(h4) {
    margin: 26px 0 12px;
    color: $text-color-primary;
    font-weight: 700;
    line-height: 1.45;
  }

  :deep(p) {
    margin-bottom: 16px;
  }

  :deep(ul),
  :deep(ol) {
    margin: 0 0 16px;
    padding-left: 1.7em;
  }

  /*
   * 站点级 global.scss 给 ul/ol 设了 list-style: none（导航、栅格这类布局列表要用），
   * 富文本正文不能跟着丢符号：站长在正文里写的「1. 维护时间」必须真的显示成编号列表，
   * 否则作者看到的编号在页面上凭空消失。这段是正文列表的唯一定义点，
   * 以后新增正文容器也要照着补。
   */
  :deep(ul) {
    list-style: disc;
  }

  :deep(ol) {
    list-style: decimal;
  }

  /* 多级列表换符号，否则两层都用同一套符号，看不出层级 */
  :deep(ul ul) {
    list-style: circle;
  }

  :deep(ul ul ul) {
    list-style: square;
  }

  :deep(ol ol) {
    list-style: lower-alpha;
  }

  :deep(li) {
    margin-bottom: 8px;
  }

  /* markdown 松散列表（项之间有空行）会给每个 li 套一层 <p>，
     段落 16px 的下边距搬进列表里就变成「四个独立段落」，这里收紧 */
  :deep(li > p) {
    margin-bottom: 6px;
  }

  :deep(li > p:last-child) {
    margin-bottom: 0;
  }

  :deep(li > ul),
  :deep(li > ol) {
    margin-bottom: 0;
  }

  :deep(a) {
    color: $color-primary;
  }

  :deep(pre) {
    margin-bottom: 16px;
    padding: 16px;
    overflow-x: auto;
    background: $bg-color-soft;
    color: $text-color-primary;
  }

  :deep(code) {
    padding: 2px 6px;
    background: $bg-color-soft;
    color: $color-primary;
  }

  :deep(blockquote) {
    margin: 0 0 16px;
    padding: 12px 16px;
    border-left: 4px solid $color-primary-border;
    background: $bg-color-soft;
    color: $text-color-secondary;
  }

  :deep(table) {
    width: 100%;
    margin-bottom: 16px;
    border-collapse: collapse;
  }

  :deep(th),
  :deep(td) {
    padding: 10px 12px;
    border: 1px solid $divider-color;
    text-align: left;
  }

  :deep(th) {
    background: $bg-color-soft;
  }

  :deep(img) {
    max-width: 100%;
    height: auto;
  }
}

.reader-empty {
  border: 1px solid $border-color;
  background: $bg-color-card;
  padding: 48px 20px;
}

.reader-sidebar {
  display: grid;
  gap: 16px;
}

.sidebar-card {
  padding: 18px;
}

.sidebar-card__title {
  padding-bottom: 12px;
  border-bottom: 1px solid $divider-color;
  color: $text-color-primary;
  font-size: 16px;
  font-weight: 600;
}

.category-list,
.toc-list {
  display: grid;
  gap: 8px;
  margin-top: 16px;
}

.category-item,
.toc-item {
  width: 100%;
  border: 1px solid transparent;
  background: transparent;
  text-align: left;
  cursor: pointer;
  transition:
    color $motion-fast ease,
    border-color $motion-fast ease,
    background-color $motion-fast ease;
}

.category-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  padding: 12px;
  color: $text-color-secondary;

  &:hover,
  &.is-active {
    border-color: $color-primary-border;
    background: $color-primary-soft;
    color: $color-primary;
  }
}

.category-item__name {
  min-width: 0;
  flex: 1;
}

.category-item__count {
  padding: 1px 8px;
  background: $bg-color-card;
  color: $text-color-placeholder;
  font-size: 12px;
}

.toc-item {
  padding: 8px 0;
  color: $text-color-secondary;
  font-size: 13px;
  line-height: 1.6;

  &:hover {
    color: $color-primary;
  }

  &.level-3 {
    padding-left: 12px;
  }

  &.level-4 {
    padding-left: 24px;
  }
}

@media (max-width: 1200px) {
  .reader-layout {
    grid-template-columns: 1fr;
  }
}

@media (max-width: 768px) {
  .reader-article {
    padding: 18px 16px 22px;
  }

  .reader-article__header h1 {
    font-size: 22px;
  }
}

// ---- 打印样式 ----
@media print {
  .reader-breadcrumb,
  .reader-sidebar {
    display: none !important;
  }

  .reader-layout {
    display: block;
  }

  .reader-article {
    border: none;
    box-shadow: none;
    padding: 0;
  }

  .reader-content {
    font-size: 12pt;
    line-height: 1.8;
    color: #000;

    :deep(a) {
      color: #000;
      text-decoration: underline;
    }
  }
}
</style>
