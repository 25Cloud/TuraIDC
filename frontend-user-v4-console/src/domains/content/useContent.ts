import { MessagePlugin } from 'tdesign-vue-next';
import { computed, nextTick, ref, watch } from 'vue';
import type { LocationQueryRaw, RouteLocationRaw } from 'vue-router';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { t } from '@/locales';
import type {
  ApiEnvelope,
  ContentArticleRecord,
  ContentCategoryRecord,
  ContentDetailPayload,
  ContentListPayload,
  ContentOverviewPayload,
} from '@/types/client';
import { renderMarkdown } from '@/utils/markdown';

type ContentType = 'notice' | 'help';

interface TocItem {
  id: string;
  label: string;
  level: number;
}

type ListQueryParams = Record<string, unknown> & {
  page: number;
  page_size: number;
  category_id?: number;
  keyword?: string;
};

interface ContentListConfig {
  pageTitle: string;
  detailTitle: string;
  heroDescription: string;
  searchPlaceholder: string;
  emptyText: string;
  allCategoryLabel: string;
  hotTitle: string;
  secondaryTitle: string;
  categoryTitle: string;
  routeBasePath: string;
  detailRouteName: 'ClientNoticeDetail' | 'ClientHelpDetail';
  overviewCategoryKey: keyof Pick<ContentOverviewPayload, 'notice_categories' | 'help_categories'>;
  fetchList: (params?: Record<string, unknown>) => Promise<ApiEnvelope<ContentListPayload>>;
  fetchDetail: (id: number | string) => Promise<ApiEnvelope<ContentDetailPayload>>;
  keywordSuggestions: string[];
}

const CONTENT_CONFIG: Record<ContentType, ContentListConfig> = {
  notice: {
    get pageTitle() {
      return t('content.notice.pageTitle');
    },
    get detailTitle() {
      return t('content.notice.detailTitle');
    },
    get heroDescription() {
      return t('content.notice.heroDescription');
    },
    get searchPlaceholder() {
      return t('content.notice.searchPlaceholder');
    },
    emptyText: t('content.notice.empty'),
    get allCategoryLabel() {
      return t('content.notice.allCategory');
    },
    get hotTitle() {
      return t('content.notice.hot');
    },
    get secondaryTitle() {
      return t('content.notice.recent');
    },
    get categoryTitle() {
      return t('content.notice.categories');
    },
    routeBasePath: '/client/notices',
    detailRouteName: 'ClientNoticeDetail',
    overviewCategoryKey: 'notice_categories',
    fetchList: clientApi.notices,
    fetchDetail: clientApi.noticeDetail,
    keywordSuggestions: ['服务条款', '公告通知', '云服务器', '产品更新'],
  },
  help: {
    get pageTitle() {
      return t('content.help.pageTitle');
    },
    get detailTitle() {
      return t('content.help.detailTitle');
    },
    get heroDescription() {
      return t('content.help.heroDescription');
    },
    get searchPlaceholder() {
      return t('content.help.searchPlaceholder');
    },
    emptyText: t('content.help.empty'),
    get allCategoryLabel() {
      return t('content.help.allCategory');
    },
    get hotTitle() {
      return t('content.help.hot');
    },
    get secondaryTitle() {
      return t('content.help.recent');
    },
    get categoryTitle() {
      return t('content.help.categories');
    },
    routeBasePath: '/client/help',
    detailRouteName: 'ClientHelpDetail',
    overviewCategoryKey: 'help_categories',
    fetchList: clientApi.helpArticles,
    fetchDetail: clientApi.helpDetail,
    keywordSuggestions: ['新手入门', '支付账单', '服务管理', '续费说明'],
  },
};

function getErrorMessage(error: unknown, fallback: string) {
  if (error instanceof Error && error.message) return error.message;
  if (typeof error === 'object' && error !== null && 'message' in error && typeof error.message === 'string') {
    return error.message;
  }
  return fallback;
}

function parseQueryNumber(value: unknown, fallback = 0) {
  const normalized = Array.isArray(value) ? value[0] : value;
  const parsed = Number.parseInt(String(normalized || ''), 10);
  return Number.isInteger(parsed) && parsed > 0 ? parsed : fallback;
}

function parseQueryString(value: unknown) {
  const normalized = Array.isArray(value) ? value[0] : value;
  return String(normalized || '').trim();
}

function compactQuery(query: Record<string, unknown>): LocationQueryRaw {
  const result: LocationQueryRaw = {};
  for (const [key, value] of Object.entries(query)) {
    if (value === undefined || value === null || value === '' || value === 0) {
      continue;
    }
    if (Array.isArray(value)) {
      result[key] = value.map((item) => String(item));
      continue;
    }
    result[key] = typeof value === 'number' ? value : String(value);
  }
  return result;
}

function resolveList(payload?: ContentListPayload | null) {
  return Array.isArray(payload?.list) ? payload.list : [];
}

function resolveCategories(
  payload: ContentOverviewPayload | null | undefined,
  key: keyof Pick<ContentOverviewPayload, 'notice_categories' | 'help_categories'>,
) {
  if (!payload) return [] as ContentCategoryRecord[];
  const value = payload[key];
  return Array.isArray(value) ? value : [];
}

function sortByPublishTime(list: ContentArticleRecord[]) {
  return [...list].sort((a, b) => {
    const timeA = new Date(a.publish_at || a.created_at || 0).getTime();
    const timeB = new Date(b.publish_at || b.created_at || 0).getTime();
    return timeB - timeA;
  });
}

export function useContentList(contentType: ContentType) {
  const route = useRoute();
  const router = useRouter();
  const config = CONTENT_CONFIG[contentType];
  const loading = ref(false);
  // 列表取数失败的原因：页面据此渲染「加载失败 + 重新加载」，
  // 不能只弹一条 toast 就把空列表当成「本来就没有内容」。
  const listError = ref('');
  const categories = ref<ContentCategoryRecord[]>([]);
  const articleList = ref<ContentArticleRecord[]>([]);
  const hotArticles = ref<ContentArticleRecord[]>([]);
  const recentArticles = ref<ContentArticleRecord[]>([]);
  const keyword = ref('');
  const page = ref(1);
  const pageSize = 10;
  const total = ref(0);
  const activeCategoryId = ref(0);

  const heroKeywords = computed(() => {
    const names = categories.value
      .slice(0, 5)
      .map((item) => String(item.name || ''))
      .filter(Boolean);
    return names.length ? names : [...config.keywordSuggestions];
  });

  const currentCategoryLabel = computed(() => {
    const matched = categories.value.find((item) => Number(item.id) === activeCategoryId.value);
    return matched?.name || config.allCategoryLabel;
  });

  async function loadOverview() {
    const response = await clientApi.contentOverview();
    categories.value = resolveCategories(response.data, config.overviewCategoryKey);
  }

  async function loadList() {
    const params: ListQueryParams = {
      page: page.value,
      page_size: pageSize,
    };
    if (activeCategoryId.value > 0) params.category_id = activeCategoryId.value;
    if (keyword.value) params.keyword = keyword.value;

    const response = await config.fetchList(params);
    const payload = response.data;
    articleList.value = resolveList(payload);
    total.value = Number(payload.total || 0);
    if (!categories.value.length) {
      categories.value = Array.isArray(payload.categories) ? payload.categories : [];
    }
  }

  async function loadSidebarContent() {
    const response = await config.fetchList({ page: 1, page_size: 20 });
    const list = resolveList(response.data);
    hotArticles.value = [...list].sort((a, b) => Number(b.view_count || 0) - Number(a.view_count || 0)).slice(0, 5);
    recentArticles.value = sortByPublishTime(list).slice(0, 5);
  }

  async function syncPage() {
    loading.value = true;
    listError.value = '';
    try {
      keyword.value = parseQueryString(route.query.keyword);
      page.value = parseQueryNumber(route.query.page, 1);
      activeCategoryId.value = parseQueryNumber(route.query.category, 0);
      await Promise.all([loadOverview(), loadList(), loadSidebarContent()]);
    } catch (error: unknown) {
      const message = getErrorMessage(error, `${config.pageTitle}加载失败`);
      listError.value = message;
      MessagePlugin.error(message);
    } finally {
      loading.value = false;
    }
  }

  function replaceListQuery(nextQuery: Record<string, unknown>) {
    router.replace({
      path: config.routeBasePath,
      query: compactQuery(nextQuery),
    });
  }

  function selectCategory(categoryId: unknown) {
    activeCategoryId.value = Number(categoryId || 0);
    page.value = 1;
    replaceListQuery({ ...route.query, category: activeCategoryId.value || undefined, page: undefined });
  }

  function updatePage(pageInfo: { current?: number }) {
    const nextPage = Number(pageInfo?.current || page.value || 1);
    page.value = nextPage;
    replaceListQuery({ ...route.query, page: nextPage > 1 ? nextPage : undefined });
  }

  function submitSearch() {
    page.value = 1;
    replaceListQuery({ ...route.query, keyword: keyword.value.trim() || undefined, page: undefined });
  }

  function applyKeyword(value: string) {
    keyword.value = value;
    submitSearch();
  }

  function buildDetailRoute(item: ContentArticleRecord): RouteLocationRaw {
    return {
      name: config.detailRouteName,
      params: { id: item.id },
      query: compactQuery({
        category: activeCategoryId.value || undefined,
        keyword: keyword.value || undefined,
        page: page.value > 1 ? page.value : undefined,
      }),
    };
  }

  watch(
    () => [route.query.category, route.query.keyword, route.query.page],
    () => {
      void syncPage();
    },
    { immediate: true },
  );

  return {
    config,
    loading,
    listError,
    // 失败态重试：重新走一遍 syncPage（路由 watch 已 immediate 跑过，重试不能再靠它）
    reload: syncPage,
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
  };
}

export function useContentDetail(contentType: ContentType) {
  const route = useRoute();
  const router = useRouter();
  const config = CONTENT_CONFIG[contentType];
  const loading = ref(false);
  // 详情取数失败的原因：正文区据此渲染「加载失败 + 重新加载」而不是一句空描述
  const listError = ref('');
  const categories = ref<ContentCategoryRecord[]>([]);
  const currentArticle = ref<ContentDetailPayload | null>(null);
  const currentCategoryId = ref<number | null>(null);
  const tocItems = ref<TocItem[]>([{ id: 'article-top', label: t('content.article.fullText'), level: 1 }]);
  const contentRef = ref<HTMLElement | null>(null);

  const backToListRoute = computed<RouteLocationRaw>(() => ({
    path: config.routeBasePath,
    query: compactQuery({
      category: route.query.category,
      keyword: route.query.keyword,
      page: route.query.page,
    }),
  }));

  const timeLabel = computed(() => (contentType === 'help' ? '更新时间' : '发布时间'));
  const currentCategoryName = computed(() => {
    const matched = categories.value.find((item) => Number(item.id) === currentCategoryId.value);
    return matched?.name || currentArticle.value?.category_name || config.pageTitle;
  });
  const currentPublisher = computed(
    () =>
      currentArticle.value?.creator?.nickname ||
      currentArticle.value?.creator?.username ||
      currentArticle.value?.operator ||
      '官方客服',
  );
  /**
   * 发布时间遵循站长在后台配置的 publish_at（留空才由后端落当前时间）。
   * 不能用 updated_at 优先：编辑一次正文就把发布时间挪到编辑时刻，
   * 站长配置的时间等于白填。兜底：publish_at → last_published_at → created_at。
   * 与 www 端 ContentDetailPage 保持同一口径。
   */
  const currentPublishTime = computed(
    () =>
      currentArticle.value?.publish_at ||
      currentArticle.value?.last_published_at ||
      currentArticle.value?.created_at ||
      '--',
  );
  const articleContentHtml = computed(() =>
    renderMarkdown(currentArticle.value?.content, {
      imageAltFallback: currentArticle.value?.title || config.detailTitle || '相关文章配图',
    }),
  );

  async function loadOverview() {
    const response = await clientApi.contentOverview();
    categories.value = resolveCategories(response.data, config.overviewCategoryKey);
  }

  async function loadArticleDetail(articleId: unknown) {
    const normalizedId = Number(articleId);
    const response = await config.fetchDetail(
      Number.isFinite(normalizedId) && normalizedId > 0 ? normalizedId : String(articleId),
    );
    currentArticle.value = response.data || null;
    currentCategoryId.value = Number(response.data?.category_id || 0) || null;
  }

  async function syncPage() {
    loading.value = true;
    listError.value = '';
    try {
      await Promise.all([loadOverview(), loadArticleDetail(route.params.id)]);
    } catch (error: unknown) {
      const message = getErrorMessage(error, `${config.detailTitle}加载失败`);
      listError.value = message;
      MessagePlugin.error(message);
    } finally {
      loading.value = false;
    }
  }

  function goCategoryList(categoryId: unknown) {
    router.push({
      path: config.routeBasePath,
      query: compactQuery({ category: categoryId }),
    });
  }

  function scrollToAnchor(anchorId: string) {
    document.getElementById(anchorId)?.scrollIntoView({
      behavior: 'smooth',
      block: 'start',
    });
  }

  function buildToc() {
    const container = contentRef.value;
    if (!container) {
      tocItems.value = [{ id: 'article-top', label: t('content.article.fullText'), level: 1 }];
      return;
    }

    const headings = Array.from(container.querySelectorAll('h1, h2, h3, h4'));
    const items: TocItem[] = [{ id: 'article-top', label: t('content.article.fullText'), level: 1 }];
    headings.forEach((heading, index) => {
      const label = heading.textContent?.trim();
      if (!label) return;
      const id = `${contentType}-heading-${currentArticle.value?.id || 'current'}-${index + 1}`;
      heading.id = id;
      items.push({
        id,
        label,
        level: Number.parseInt(heading.tagName.slice(1), 10) || 2,
      });
    });
    tocItems.value = items;
  }

  watch(
    () => route.params.id,
    () => {
      void syncPage();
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

  return {
    config,
    loading,
    listError,
    // 失败态重试：重新走一遍 syncPage
    reload: syncPage,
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
  };
}
