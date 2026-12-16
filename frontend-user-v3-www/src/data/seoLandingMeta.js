import { t } from "@/locales";
// SEO 落地页的轻量 meta 数据与路由工具。
// 仅包含路由注册与结构化数据所需的字段（约 1KB），
// 全量正文文案（hero/features/scenarios 等）保留在 seoLandingPages.js，
// 由懒加载的落地页组件引入，避免约 8.9KB 全量数据进入每页首屏 entry chunk。

// 文案字段全部用 getter：读取时才按当前语言求值。模块顶层 t() 会把文案
// 钉死在首屏语言上，切换语言后路由 meta 与结构化数据不再跟随（第 9 批审计缺陷）。
// 注意：这里的 getter 不会被 vue-router 的 meta 合并破坏（page 对象被直接
// 引用，不走 record.meta 的 Object.assign 浅合并）；route.meta 上的
// title/description/keywords 必须用函数字段（见 buildSeoLandingRouteMeta）。
export const seoLandingMetaPages = [
  {
    slug: "cloud-server",
    path: "/cloud-server",
    routeName: "WwwSeoCloudServer",
    get keyword() {
      return t("seoLanding.cloudServer.keyword");
    },
    get title() {
      return t("seoLanding.cloudServer.title");
    },
    get description() {
      return t("seoLanding.cloudServer.description");
    },
    get keywords() {
      return t("seoLanding.cloudServer.keywords");
    },
    changefreq: "weekly",
    priority: "0.9",
    get heroTitle() {
      return t("seoLanding.cloudServer.heroTitle");
    },
    get heroSummary() {
      return t("seoLanding.cloudServer.heroSummary");
    },
  },
  {
    slug: "hong-kong-server",
    path: "/hong-kong-server",
    routeName: "WwwSeoHongKongServer",
    get keyword() {
      return t("seoLanding.hongKongServer.keyword");
    },
    get title() {
      return t("seoLanding.hongKongServer.title");
    },
    get description() {
      return t("seoLanding.hongKongServer.description");
    },
    get keywords() {
      return t("seoLanding.hongKongServer.keywords");
    },
    changefreq: "weekly",
    priority: "0.8",
    get heroTitle() {
      return t("seoLanding.hongKongServer.heroTitle");
    },
    get heroSummary() {
      return t("seoLanding.hongKongServer.heroSummary");
    },
  },
  {
    slug: "us-server",
    path: "/us-server",
    routeName: "WwwSeoUsServer",
    get keyword() {
      return t("seoLanding.meta.usServer.keyword");
    },
    get title() {
      return t("seoLanding.meta.usServer.title");
    },
    get description() {
      return t("seoLanding.meta.usServer.description");
    },
    get keywords() {
      return t("seoLanding.meta.usServer.keywords");
    },
    changefreq: "weekly",
    priority: "0.8",
    get heroTitle() {
      return t("seoLanding.meta.usServer.heroTitle");
    },
    get heroSummary() {
      return t("seoLanding.meta.usServer.heroSummary");
    },
  },
  {
    slug: "high-defense-server",
    path: "/high-defense-server",
    routeName: "WwwSeoHighDefenseServer",
    get keyword() {
      return t("seoLanding.meta.highDefenseServer.keyword");
    },
    get title() {
      return t("seoLanding.meta.highDefenseServer.title");
    },
    get description() {
      return t("seoLanding.meta.highDefenseServer.description");
    },
    get keywords() {
      return t("seoLanding.meta.highDefenseServer.keywords");
    },
    changefreq: "weekly",
    priority: "0.8",
    get heroTitle() {
      return t("seoLanding.meta.highDefenseServer.heroTitle");
    },
    get heroSummary() {
      return t("seoLanding.meta.highDefenseServer.heroSummary");
    },
  },
  {
    slug: "cloud-pc",
    path: "/cloud-pc",
    routeName: "WwwSeoCloudPc",
    get keyword() {
      return t("seoLanding.meta.cloudPc.keyword");
    },
    get title() {
      return t("seoLanding.meta.cloudPc.title");
    },
    get description() {
      return t("seoLanding.meta.cloudPc.description");
    },
    get keywords() {
      return t("seoLanding.meta.cloudPc.keywords");
    },
    changefreq: "weekly",
    priority: "0.7",
    get heroTitle() {
      return t("seoLanding.meta.cloudPc.heroTitle");
    },
    get heroSummary() {
      return t("seoLanding.meta.cloudPc.heroSummary");
    },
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

/**
 * 结构化数据的 inLanguage 用 BCP-47（zh-CN / en-US / zh-TW / zh-HK）。
 * 语言由调用方传入：pageMeta 在应用路由 meta 时读 <html lang>
 * （applyDocumentLang 已在语言初始化与切换时维护），sitemap 等静态场景
 * 用默认 zh-CN。未识别的值一律回落 zh-CN，避免下发非法的 language tag。
 */
function resolveSiteLanguage(language) {
  const normalized = String(language || "")
    .trim()
    .replace("_", "-");
  return ["zh-CN", "en-US", "zh-TW", "zh-HK"].includes(normalized)
    ? normalized
    : "zh-CN";
}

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
  language = "zh-CN",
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
    inLanguage: resolveSiteLanguage(language),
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
    inLanguage: resolveSiteLanguage(language),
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
    // title/description/keywords 必须是函数字段而非 getter：vue-router 每次
    // 导航解析用 Object.assign 浅合并 record.meta（mergeMetaFields），getter
    // 会在合并瞬间被求值钉死成静态值，函数引用则原样保留到 route.meta，
    // 语言切换后重新读取（applyRouteMeta → 函数调用）才能取到当前语言文案。
    title: () => page.title,
    description: () => page.description,
    keywords: () => page.keywords,
    canonical: page.path,
    seoLandingPath: page.path,
    seoLanding: true,
    structuredData: ({ siteUrl, siteBrand, language } = {}) =>
      buildSeoLandingStructuredData(page, siteUrl, siteBrand, language),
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
