import { t } from "@/locales";
// 正文文案在函数体里用 t() 实时求值，每次调用按当前语言重建：切换语言后
// 落地页 computed 重新取数即可跟随，无需刷新页面（第 9 批审计缺陷修复）。
export function buildSeoLandingPages() {
  return [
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
      hero: {
        eyebrow: t("seoLanding.pages.cloudServer.hero.eyebrow"),
        title: t("seoLanding.cloudServer.heroTitle"),
        summary: t("seoLanding.cloudServer.heroSummary"),
        points: [
          t("seoLanding.pages.common.flexibleConfig"),
          t("seoLanding.cloudServer.hero.points.fastDelivery"),
          t("seoLanding.cloudServer.hero.points.ticketSupport"),
        ],
        stats: [
          {
            value: t("seoLanding.cloudServer.hero.stats.specs.value"),
            label: t("seoLanding.cloudServer.hero.stats.specs.label"),
          },
          {
            value: t("seoLanding.cloudServer.hero.stats.os.value"),
            label: t("seoLanding.cloudServer.hero.stats.os.label"),
          },
          {
            value: t("seoLanding.cloudServer.hero.stats.onDemand.value"),
            label: t("seoLanding.cloudServer.hero.stats.onDemand.label"),
          },
        ],
      },
      visual: {
        src: "/img/website/solutions/website.svg",
        alt: t("seoLanding.cloudServer.hero.visualAlt"),
      },
      features: [
        {
          title: t("seoLanding.cloudServer.features.scalable.title"),
          description: t(
            "seoLanding.cloudServer.features.scalable.description",
          ),
        },
        {
          title: t("seoLanding.cloudServer.features.standardized.title"),
          description: t(
            "seoLanding.cloudServer.features.standardized.description",
          ),
        },
        {
          title: t("seoLanding.cloudServer.features.support.title"),
          description: t("seoLanding.cloudServer.features.support.description"),
        },
      ],
      scenarios: [
        {
          title: t("seoLanding.cloudServer.scenarios.marketingSite.title"),
          description: t(
            "seoLanding.cloudServer.scenarios.marketingSite.description",
          ),
        },
        {
          title: t("seoLanding.cloudServer.scenarios.devTest.title"),
          description: t(
            "seoLanding.cloudServer.scenarios.devTest.description",
          ),
        },
        {
          title: t("seoLanding.cloudServer.scenarios.smbSystem.title"),
          description: t(
            "seoLanding.cloudServer.scenarios.smbSystem.description",
          ),
        },
      ],
      faqs: [
        {
          question: t("seoLanding.cloudServer.faqs.useCases.question"),
          answer: t("seoLanding.cloudServer.faqs.useCases.answer"),
        },
        {
          question: t("seoLanding.cloudServer.faqs.sizing.question"),
          answer: t("seoLanding.cloudServer.faqs.sizing.answer"),
        },
        {
          question: t("seoLanding.cloudServer.faqs.vsDedicated.question"),
          answer: t("seoLanding.cloudServer.faqs.vsDedicated.answer"),
        },
      ],
      relatedLinks: [
        {
          label: t("seoLanding.pages.relatedLinks.viewProductsServices"),
          to: "/products",
        },
        {
          label: t("seoLanding.cloudServer.relatedLinks.helpCenter"),
          to: "/help",
        },
        {
          label: t("seoLanding.cloudServer.relatedLinks.aboutUs"),
          to: "/about",
        },
      ],
      cta: {
        title: t("seoLanding.cloudServer.cta.title"),
        description: t("seoLanding.cloudServer.cta.description"),
        primaryText: t("seoLanding.pages.cta.viewProductConfig"),
        primaryTo: "/products",
        secondaryText: t("seoLanding.pages.cta.registerAccount"),
        secondaryConsolePath: "/client/register",
      },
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
      hero: {
        eyebrow: t("seoLanding.tag.crossBorderAccess"),
        title: t("seoLanding.hongKongServer.heroTitle"),
        summary: t("seoLanding.hongKongServer.heroSummary"),
        points: [
          t("seoLanding.tag.apacAccess"),
          t("seoLanding.tag.foreignTradeSite"),
          t("seoLanding.tag.flexibleDeployment"),
        ],
        stats: [
          {
            value: t("seoLanding.tag.hongKongNode"),
            label: t("seoLanding.highlight.apacAccessScenario"),
          },
          {
            value: t("seoLanding.tag.multipleBandwidth"),
            label: t("seoLanding.highlight.selectBySiteTraffic"),
          },
          {
            value: t("seoLanding.tag.ticketSupport"),
            label: t("seoLanding.highlight.networkSystemTroubleshooting"),
          },
        ],
      },
      visual: {
        src: "/img/website/solutions/go-global.svg",
        alt: t("seoLanding.figure.crossBorderScenario"),
      },
      features: [
        {
          title: t("seoLanding.highlight.crossBorderEntry"),
          description: t("seoLanding.paragraph.hongKongNodeCommonUse"),
        },
        {
          title: t("seoLanding.highlight.shorterDeploymentChain"),
          description: t("seoLanding.paragraph.migrationInOneFlow"),
        },
        {
          title: t("seoLanding.highlight.easyToScaleLater"),
          description: t("seoLanding.paragraph.growthUpgrade"),
        },
      ],
      scenarios: [
        {
          title: t("seoLanding.scenario.foreignTradeShowcase"),
          description: t("seoLanding.scenario.foreignTradeShowcaseDesc"),
        },
        {
          title: t("seoLanding.scenario.crossBorderEntry"),
          description: t("seoLanding.scenario.crossBorderEntryDesc"),
        },
        {
          title: t("seoLanding.scenario.overseasStaging"),
          description: t("seoLanding.scenario.overseasStagingDesc"),
        },
      ],
      faqs: [
        {
          question: t("seoLanding.faq.suitableWorkloadsQ"),
          answer: t("seoLanding.faq.suitableWorkloadsA"),
        },
        {
          question: t("seoLanding.faq.mainlandAccessQ"),
          answer: t("seoLanding.faq.mainlandAccessA"),
        },
        {
          question: t("seoLanding.faq.bandwidthSelectionQ"),
          answer: t("seoLanding.faq.bandwidthSelectionA"),
        },
      ],
      relatedLinks: [
        {
          label: t("seoLanding.pages.relatedLinks.viewCloudServer"),
          to: "/cloud-server",
        },
        { label: t("seoLanding.cta.viewUsServers"), to: "/us-server" },
        {
          label: t("seoLanding.pages.relatedLinks.viewProductsServices"),
          to: "/products",
        },
      ],
      cta: {
        title: t("seoLanding.cta.chooseHongKongForCrossBorder"),
        description: t("seoLanding.cta.chooseHongKongTip"),
        primaryText: t("seoLanding.pages.cta.viewProductConfig"),
        primaryTo: "/products",
        secondaryText: t("seoLanding.pages.cta.submitConsultationTicket"),
        secondaryConsolePath: "/client/tickets",
      },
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
      hero: {
        eyebrow: t("seoLanding.related.overseasNode"),
        title: t("seoLanding.meta.usServer.heroTitle"),
        summary: t("seoLanding.meta.usServer.heroSummary"),
        points: [
          t("seoLanding.related.overseasDeployment"),
          t("seoLanding.related.websiteHosting"),
          t("seoLanding.related.serviceTesting"),
        ],
        stats: [
          {
            value: t("seoLanding.related.overseasAccess"),
            label: t("seoLanding.related.fitOverseasAudience"),
          },
          {
            value: t("seoLanding.pages.common.flexibleConfig"),
            label: t("seoLanding.related.selectBySystemBandwidth"),
          },
          {
            value: t("seoLanding.feature.unifiedManagement"),
            label: t("seoLanding.feature.unifiedManagementDescription"),
          },
        ],
      },
      visual: {
        src: "/img/website/solutions/go-global.svg",
        alt: t("seoLanding.diagram.usServerOverseasDeployment"),
      },
      features: [
        {
          title: t("seoLanding.diagram.usServerOverseasDeploymentLabel"),
          description: t(
            "seoLanding.diagram.usServerOverseasDeploymentDescription",
          ),
        },
        {
          title: t("seoLanding.feature.easyTrialRun"),
          description: t("seoLanding.feature.easyTrialRunDescription"),
        },
        {
          title: t("seoLanding.feature.unifiedBilling"),
          description: t("seoLanding.feature.unifiedBillingDescription"),
        },
      ],
      scenarios: [
        {
          title: t("seoLanding.feature.overseasWebsite"),
          description: t("seoLanding.feature.overseasWebsiteDescription"),
        },
        {
          title: t("seoLanding.feature.crossBorderAppService"),
          description: t("seoLanding.feature.crossBorderAppServiceDescription"),
        },
        {
          title: t("seoLanding.feature.overseasLinkValidation"),
          description: t(
            "seoLanding.feature.overseasLinkValidationDescription",
          ),
        },
      ],
      faqs: [
        {
          question: t("seoLanding.faq.usServerForDomesticBusinessQuestion"),
          answer: t("seoLanding.faq.usServerForDomesticBusinessAnswer"),
        },
        {
          question: t("seoLanding.faq.usServerAsTestEnvironmentQuestion"),
          answer: t("seoLanding.faq.usServerAsTestEnvironmentAnswer"),
        },
        {
          question: t("seoLanding.faq.chooseOverseasServerQuestion"),
          answer: t("seoLanding.faq.chooseOverseasServerAnswer"),
        },
      ],
      relatedLinks: [
        {
          label: t("seoLanding.cta.viewHongKongServers"),
          to: "/hong-kong-server",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewCloudServer"),
          to: "/cloud-server",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewHelpCenter"),
          to: "/help",
        },
      ],
      cta: {
        title: t("seoLanding.feature.overseasBusinessEntry"),
        description: t("seoLanding.feature.overseasBusinessEntryDescription"),
        primaryText: t("seoLanding.pages.cta.viewProductConfig"),
        primaryTo: "/products",
        secondaryText: t("seoLanding.pages.cta.registerAccount"),
        secondaryConsolePath: "/client/register",
      },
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
      hero: {
        eyebrow: t("seoLanding.pages.common.securityProtection"),
        title: t("seoLanding.meta.highDefenseServer.heroTitle"),
        summary: t("seoLanding.meta.highDefenseServer.heroSummary"),
        points: [
          t("seoLanding.ddos.scenarioProtection"),
          t("seoLanding.ddos.scenarioBusinessContinuity"),
          t("seoLanding.ddos.scenarioIssueTracking"),
        ],
        stats: [
          {
            value: t("seoLanding.ddos.scenarioHighRiskBusiness"),
            label: t("seoLanding.ddos.scenarioGameAndApi"),
          },
          {
            value: t("seoLanding.ddos.tagTraceable"),
            label: t("seoLanding.ddos.tagTraceableDescription"),
          },
          {
            value: t("seoLanding.ddos.tagCombinable"),
            label: t("seoLanding.ddos.tagCombinableDescription"),
          },
        ],
      },
      visual: {
        src: "/img/website/solutions/security.svg",
        alt: t("seoLanding.diagram.ddosProtectionScenarios"),
      },
      features: [
        {
          title: t("seoLanding.diagram.ddosProtectionScenariosLabel"),
          description: t(
            "seoLanding.diagram.ddosProtectionScenariosDescription",
          ),
        },
        {
          title: t("seoLanding.feature.centralizedTroubleshooting"),
          description: t("seoLanding.feature.centralizedManagement"),
        },
        {
          title: t("seoLanding.serverPlan.matchWorkload"),
          description: t("seoLanding.serverPlan.matchWorkloadDesc"),
        },
      ],
      scenarios: [
        {
          title: t("seoLanding.game.workloadEntry"),
          description: t("seoLanding.game.workloadEntryDesc"),
        },
        {
          title: t("seoLanding.campaign.pages"),
          description: t("seoLanding.campaign.pagesDesc"),
        },
        {
          title: t("seoLanding.api.services"),
          description: t("seoLanding.api.servicesDesc"),
        },
      ],
      faqs: [
        {
          question: t("seoLanding.faq.ddosVsCloud"),
          answer: t("seoLanding.faq.ddosVsCloudAnswer"),
        },
        {
          question: t("seoLanding.faq.ddosForEverySite"),
          answer: t("seoLanding.faq.ddosForEverySiteAnswer"),
        },
        {
          question: t("seoLanding.faq.ddosPreparation"),
          answer: t("seoLanding.faq.ddosPreparationAnswer"),
        },
      ],
      relatedLinks: [
        {
          label: t("seoLanding.pages.relatedLinks.viewCloudServer"),
          to: "/cloud-server",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewHelpCenter"),
          to: "/help",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewProductsServices"),
          to: "/products",
        },
      ],
      cta: {
        title: t("seoLanding.ddos.highRiskPlan"),
        description: t("seoLanding.ddos.highRiskPlanDesc"),
        primaryText: t("seoLanding.pages.cta.viewProductConfig"),
        primaryTo: "/products",
        secondaryText: t("seoLanding.pages.cta.submitConsultationTicket"),
        secondaryConsolePath: "/client/tickets",
      },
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
      hero: {
        eyebrow: t("seoLanding.cloudDesktop.cloudDesktop"),
        title: t("seoLanding.meta.cloudPc.heroTitle"),
        summary: t("seoLanding.meta.cloudPc.heroSummary"),
        points: [
          t("seoLanding.cloudDesktop.remoteAccess"),
          t("seoLanding.cloudDesktop.lightweightDesktop"),
          t("seoLanding.cloudDesktop.accountManagement"),
        ],
        stats: [
          {
            value: t("seoLanding.cloudDesktop.runsInCloud"),
            label: t("seoLanding.cloudDesktop.lessLocalDependency"),
          },
          {
            value: t("seoLanding.cloudDesktop.flexibleUse"),
            label: t("seoLanding.cloudDesktop.shortAndLongTerm"),
          },
          {
            value: t("seoLanding.cloudDesktop.singleEntry"),
            label: t("seoLanding.cloudDesktop.consoleAndRenewal"),
          },
        ],
      },
      visual: {
        src: "/img/website/solutions/government.svg",
        alt: t("seoLanding.cloudDesktop.remoteWorkAlt"),
      },
      features: [
        {
          title: t("seoLanding.cloudDesktop.lowerDeviceBarrier"),
          description: t("seoLanding.cloudDesktop.cloudResourceDesc"),
        },
        {
          title: t("seoLanding.cloudDesktop.temporaryProject"),
          description: t("seoLanding.cloudDesktop.temporaryProjectDesc"),
        },
        {
          title: t("seoLanding.cloudDesktop.easyAccountManagement"),
          description: t("seoLanding.cloudPc.unifiedAccount.desc"),
        },
      ],
      scenarios: [
        {
          title: t("seoLanding.cloudPc.remoteWork.title"),
          description: t("seoLanding.cloudPc.remoteWork.desc"),
        },
        {
          title: t("seoLanding.cloudPc.softwareTesting.title"),
          description: t("seoLanding.cloudPc.softwareTesting.desc"),
        },
        {
          title: t("seoLanding.cloudPc.demoTraining.title"),
          description: t("seoLanding.cloudPc.demoTraining.desc"),
        },
      ],
      faqs: [
        {
          question: t("seoLanding.cloudPc.faq.whoIsItFor.question"),
          answer: t("seoLanding.cloudPc.faq.whoIsItFor.answer"),
        },
        {
          question: t("seoLanding.cloudPc.faq.replaceAllLocalPc.question"),
          answer: t("seoLanding.cloudPc.faq.replaceAllLocalPc.answer"),
        },
        {
          question: t("seoLanding.cloudPc.faq.vsCloudServer.question"),
          answer: t("seoLanding.cloudPc.faq.vsCloudServer.answer"),
        },
      ],
      relatedLinks: [
        {
          label: t("seoLanding.pages.relatedLinks.viewCloudServer"),
          to: "/cloud-server",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewProductsServices"),
          to: "/products",
        },
        {
          label: t("seoLanding.pages.relatedLinks.viewHelpCenter"),
          to: "/help",
        },
      ],
      cta: {
        title: t("seoLanding.cloudPc.section.remoteWorkDesktop.title"),
        description: t("seoLanding.cloudPc.section.remoteWorkDesktop.desc"),
        primaryText: t("seoLanding.pages.cta.viewProductConfig"),
        primaryTo: "/products",
        secondaryText: t("seoLanding.pages.cta.registerAccount"),
        secondaryConsolePath: "/client/register",
      },
    },
  ];
}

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
 * 未传时回落到 SEO 动态渲染注入的 window.__CW_SITE_CONFIG__，避免写死品牌。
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

  return { siteName, siteLogo };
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

export function getSeoLandingPageByPath(path) {
  const normalizedPath = normalizePath(path);
  return (
    buildSeoLandingPages().find((page) => page.path === normalizedPath) || null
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
    headline: page.hero.title,
    description: page.description,
    keywords: page.keywords,
    inLanguage: resolveSiteLanguage(language),
    isPartOf: {
      "@id": websiteId,
    },
    about: {
      "@type": "Service",
      name: page.keyword,
      description: page.hero.summary,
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
        name: t("seoLanding.breadcrumb.home"),
        item: homeUrl,
      },
      {
        "@type": "ListItem",
        position: 2,
        name: t("seoLanding.breadcrumb.productsServices"),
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

export function listSeoLandingSitemapRoutes() {
  return buildSeoLandingPages().map((page) => ({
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
