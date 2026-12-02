import {
  Bell,
  Box,
  Download,
  Files,
  Notification,
  Reading,
} from "@element-plus/icons-vue";
import { t } from "@/locales";

export const CONTENT_TYPE_NOTICE = "notice";
export const CONTENT_TYPE_HELP = "help";
export const CONTENT_SCOPE_CLIENT = "client";
export const CONTENT_SCOPE_SITE = "site";

export function getContentConfig(contentType, scope = CONTENT_SCOPE_CLIENT) {
  const isSiteScope = scope === CONTENT_SCOPE_SITE;
  const configMap = {
    [CONTENT_TYPE_NOTICE]: {
      contentType: CONTENT_TYPE_NOTICE,
      pageTitle: t("content.notice.pageTitle"),
      detailTitle: t("content.notice.detailTitle"),
      heroTitle: t("content.notice.pageTitle"),
      heroDescription: t("content.nav.newsDesc"),
      searchPlaceholder: t("content.search.placeholder"),
      emptyText: t("content.notice.empty"),
      // 与帮助中心页及控制台端统一用「全部分类」，此前公告页写「所有分类」，
      // 同一套内容页里两种叫法混用。
      allCategoryLabel: t("content.nav.allCategories"),
      hotTitle: t("content.article.hot"),
      secondaryTitle: t("content.activity.latest"),
      sidebarCategoryTitle: t("content.nav.moreSections"),
      categoryTitle: t("layout.notice.categoryTitle"),
      routeBasePath: isSiteScope ? "/notices" : "/client/notices",
      detailRouteName: isSiteScope ? "WwwNoticeDetail" : "ClientNoticeDetail",
      apiListMethod: "notices",
      apiDetailMethod: "noticeDetail",
      overviewCategoryKey: "notice_categories",
      overviewArticleKey: "notices",
      keywordSuggestions: [
        t("content.suggestions.notice.serviceTerms"),
        t("content.suggestions.notice.announcements"),
        t("content.suggestions.notice.cloudServers"),
        t("content.suggestions.notice.containerSystems"),
        t("content.suggestions.notice.acs"),
      ],
      shortcuts: isSiteScope
        ? [
            {
              key: "notices",
              label: t("content.nav.news"),
              icon: Notification,
              route: "/notices",
            },
            {
              key: "help",
              label: t("content.nav.docs"),
              icon: Files,
              route: "/help",
            },
            {
              key: "products",
              label: t("layout.nav.productCatalog"),
              icon: Box,
              route: "/products",
            },
          ]
        : [
            {
              key: "notices",
              label: t("content.nav.news"),
              icon: Notification,
              route: "/client/notices",
            },
            {
              key: "help",
              label: t("content.nav.docs"),
              icon: Files,
              route: "/client/help",
            },
            {
              key: "tools",
              label: t("content.nav.downloads"),
              icon: Download,
              route: "/client/tools",
            },
          ],
    },
    [CONTENT_TYPE_HELP]: {
      contentType: CONTENT_TYPE_HELP,
      pageTitle: t("content.help.pageTitle"),
      detailTitle: t("content.help.detailTitle"),
      heroTitle: t("content.help.pageTitle"),
      heroDescription: t("content.help.subtitle"),
      searchPlaceholder: t("content.search.placeholder"),
      emptyText: t("content.help.empty"),
      allCategoryLabel: t("content.nav.allCategories"),
      hotTitle: t("content.help.hotDocuments"),
      secondaryTitle: t("content.help.recentlyUpdated"),
      sidebarCategoryTitle: t("content.nav.moreSections"),
      categoryTitle: t("content.help.categories"),
      routeBasePath: isSiteScope ? "/help" : "/client/help",
      detailRouteName: isSiteScope ? "WwwHelpDetail" : "ClientHelpDetail",
      apiListMethod: "helpArticles",
      apiDetailMethod: "helpDetail",
      overviewCategoryKey: "help_categories",
      overviewArticleKey: "help_articles",
      keywordSuggestions: [
        t("content.suggestions.help.basics"),
        t("content.suggestions.help.billing"),
        t("content.suggestions.help.instances"),
        t("content.suggestions.help.renewals"),
        t("content.suggestions.help.console"),
      ],
      shortcuts: isSiteScope
        ? [
            // 与公告页（notices）保持同一栏目序：新闻动态 → 文档中心 → 商品目录。
            // 两页「更多栏目」此前互相镜像，顺序不一致（走查 #11）。
            {
              key: "notices",
              label: t("content.nav.news"),
              icon: Notification,
              route: "/notices",
            },
            {
              key: "help",
              label: t("content.nav.docs"),
              icon: Files,
              route: "/help",
            },
            {
              key: "products",
              label: t("layout.nav.productCatalog"),
              icon: Box,
              route: "/products",
            },
          ]
        : [
            {
              key: "help",
              label: t("content.nav.docs"),
              icon: Reading,
              route: "/client/help",
            },
            {
              key: "notices",
              label: t("content.nav.news"),
              icon: Bell,
              route: "/client/notices",
            },
            {
              key: "tools",
              label: t("content.nav.downloads"),
              icon: Download,
              route: "/client/tools",
            },
          ],
    },
  };

  return configMap[contentType] || configMap[CONTENT_TYPE_NOTICE];
}
