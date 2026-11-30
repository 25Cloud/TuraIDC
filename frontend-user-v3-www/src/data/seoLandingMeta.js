import { t } from "@/locales";
// SEO 落地页的轻量 meta 数据与路由工具。
// 仅包含路由注册与结构化数据所需的字段（约 1KB），
// 全量正文文案（hero/features/scenarios 等）保留在 seoLandingPages.js，
// 由懒加载的落地页组件引入，避免约 8.9KB 全量数据进入每页首屏 entry chunk。

export const seoLandingMetaPages = [
  {
    slug: "cloud-server",
    path: "/cloud-server",
    routeName: "WwwSeoCloudServer",
    keyword: t("seoLanding.cloudServer.keyword"),
    title: t("seoLanding.cloudServer.title"),
    description: t("seoLanding.cloudServer.description"),
    keywords: t("seoLanding.cloudServer.keywords"),
    changefreq: "weekly",
    priority: "0.9",
    heroTitle: t("seoLanding.cloudServer.heroTitle"),
    heroSummary: t("seoLanding.cloudServer.heroSummary"),
  },
  {
    slug: "hong-kong-server",
    path: "/hong-kong-server",
    routeName: "WwwSeoHongKongServer",
    keyword: t("seoLanding.hongKongServer.keyword"),
    title: t("seoLanding.hongKongServer.title"),
    description: t("seoLanding.hongKongServer.description"),
    keywords: t("seoLanding.hongKongServer.keywords"),
    changefreq: "weekly",
    priority: "0.8",
    heroTitle: t("seoLanding.hongKongServer.heroTitle"),
    heroSummary: t("seoLanding.hongKongServer.heroSummary"),
  },
  {
    slug: "us-server",
    path: "/us-server",
    routeName: "WwwSeoUsServer",
    keyword: t("seoLanding.meta.usServer.keyword"),
    title: t("seoLanding.meta.usServer.title"),
    description: t("seoLanding.meta.usServer.description"),
    keywords: t("seoLanding.meta.usServer.keywords"),
    changefreq: "weekly",
    priority: "0.8",
    heroTitle: t("seoLanding.meta.usServer.heroTitle"),
    heroSummary: t("seoLanding.meta.usServer.heroSummary"),
  },
  {
    slug: "high-defense-server",
    path: "/high-defense-server",
    routeName: "WwwSeoHighDefenseServer",
    keyword: t("seoLanding.meta.highDefenseServer.keyword"),
    title: t("seoLanding.meta.highDefenseServer.title"),
    description: t("seoLanding.meta.highDefenseServer.description"),
    keywords: t("seoLanding.meta.highDefenseServer.keywords"),
    changefreq: "weekly",
    priority: "0.8",
    heroTitle: t("seoLanding.meta.highDefenseServer.heroTitle"),
    heroSummary: t("seoLanding.meta.highDefenseServer.heroSummary"),
  },
  {
    slug: "cloud-pc",
    path: "/cloud-pc",
    routeName: "WwwSeoCloudPc",
    keyword: t("seoLanding.meta.cloudPc.keyword"),
    title: t("seoLanding.meta.cloudPc.title"),
    description: t("seoLanding.meta.cloudPc.description"),
    keywords: t("seoLanding.meta.cloudPc.keywords"),
    changefreq: "weekly",
    priority: "0.7",
    heroTitle: t("seoLanding.meta.cloudPc.heroTitle"),
    heroSummary: t("seoLanding.meta.cloudPc.heroSummary"),
  },
];

// 页脚「产品」列的链接文案。keyword 是给搜索引擎的关键词，不能直接当界面文案，
// 这里只存 locale key，渲染时由 $t 取当前语言。
const FOOTER_LABEL_KEYS = {
  "cloud-server": "layout.footer.productCloudServer",
  "hong-kong-server": "layout.footer.productHongKongServer",
  "us-server": "layout.footer.productUsServer",
  "high-defense-server": "layout.footer.productHighDefenseServer",
  "cloud-pc": "layout.footer.productCloudPc",
};

export const seoLandingFooterLinks = seoLandingMetaPages.map((page) => ({
  to: page.path,
  labelKey: FOOTER_LABEL_KEYS[page.slug],
}));

const DEFAULT_SITE_URL = "https://www.example.com";
const SITE_LANGUAGE = "zh-CN";

/**
 * 结构化数据里的站点名与 logo 来自运行时站点配置（后台可编辑），
 * 由调用方（路由 meta 的 structuredData 工厂）传入，未传时回落到
 * SEO 动态渲染注入的 window.__CW_SITE_CONFIG__，避免写死品牌。
 */
function resolveSiteBrand(siteBrand = {}) {
  const bootstrapped =
    (typeof window !== "undefined" && window.__CW_SITE_CONFIG__) || {};
  const siteName = String(
    siteBrand.siteName || bootstrapped.site_name || "",
  ).trim();
  const siteLogo = String(
    siteBrand.siteLogo || bootstrapped.site_logo || "",
  ).trim();

  return {
    siteName,
    siteLogo,
  };
}

function normalizePath(path) {
  const value = String(path || "").trim();
  if (!value) return "/";
  const withLeadingSlash = value.startsWith("/") ? value : `/${value}`;
  return withLeadingSlash === "/" ? "/" : withLeadingSlash.replace(/\/+$/, "");
}

function normalizeSiteUrl(siteUrl) {
  return (
    String(siteUrl || DEFAULT_SITE_URL).replace(/\/+$/, "") || DEFAULT_SITE_URL
  );
}

function absoluteUrl(siteUrl, path) {
  const normalizedSiteUrl = normalizeSiteUrl(siteUrl);
  const normalizedPath = normalizePath(path);
  return `${normalizedSiteUrl}${normalizedPath === "/" ? "/" : normalizedPath}`;
}

export function getSeoLandingMetaByPath(path) {
  const normalizedPath = normalizePath(path);
  return (
    seoLandingMetaPages.find((page) => page.path === normalizedPath) || null
  );
}

export function buildSeoLandingStructuredData(
  page,
  siteUrl = DEFAULT_SITE_URL,
  siteBrand = {},
) {
  const normalizedSiteUrl = normalizeSiteUrl(siteUrl);
  const { siteName, siteLogo } = resolveSiteBrand(siteBrand);
  const homeUrl = `${normalizedSiteUrl}/`;
  const productsUrl = absoluteUrl(normalizedSiteUrl, "/products");
  const pageUrl = absoluteUrl(normalizedSiteUrl, page.path);
  const organizationId = `${normalizedSiteUrl}/#organization`;
  const websiteId = `${normalizedSiteUrl}/#website`;
  const webpageId = `${pageUrl}#webpage`;

  const organization = {
    "@context": "https://schema.org",
    "@type": "Organization",
    "@id": organizationId,
    name: siteName,
    url: homeUrl,
  };
  if (siteLogo) {
    organization.logo = siteLogo;
  }

  const website = {
    "@context": "https://schema.org",
    "@type": "WebSite",
    "@id": websiteId,
    name: siteName,
    url: homeUrl,
    inLanguage: SITE_LANGUAGE,
    publisher: {
      "@id": organizationId,
    },
  };

  const structured = siteName ? [organization, website] : [];

  structured.push({
    "@context": "https://schema.org",
    "@type": "WebPage",
    "@id": webpageId,
    url: pageUrl,
    name: siteName ? `${siteName} - ${page.title}` : page.title,
    headline: page.heroTitle,
    description: page.description,
    keywords: page.keywords,
    inLanguage: SITE_LANGUAGE,
    isPartOf: {
      "@id": websiteId,
    },
    about: {
      "@type": "Service",
      name: page.keyword,
      description: page.heroSummary,
      provider: {
        "@id": organizationId,
      },
    },
  });

  structured.push({
    "@context": "https://schema.org",
    "@type": "BreadcrumbList",
    itemListElement: [
      {
        "@type": "ListItem",
        position: 1,
        name: t("layout.nav.home"),
        item: homeUrl,
      },
      {
        "@type": "ListItem",
        position: 2,
        name: t("layout.nav.productsAndServices"),
        item: productsUrl,
      },
      {
        "@type": "ListItem",
        position: 3,
        name: page.keyword,
        item: pageUrl,
      },
    ],
  });

  return structured;
}

export function buildSeoLandingRouteMeta(page) {
  return {
    title: page.title,
    description: page.description,
    keywords: page.keywords,
    canonical: page.path,
    seoLandingPath: page.path,
    seoLanding: true,
    structuredData: ({ siteUrl, siteBrand } = {}) =>
      buildSeoLandingStructuredData(page, siteUrl, siteBrand),
  };
}

export function listSeoLandingSitemapRoutes() {
  return seoLandingMetaPages.map((page) => ({
    path: page.path,
    title: page.title,
    description: page.description,
    keywords: page.keywords,
    changefreq: page.changefreq,
    priority: page.priority,
    structuredData: (siteUrl, siteBrand) =>
      buildSeoLandingStructuredData(page, siteUrl, siteBrand),
  }));
}
