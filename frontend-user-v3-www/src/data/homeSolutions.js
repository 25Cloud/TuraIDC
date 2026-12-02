import { rt, t, tm } from "@/locales";

/**
 * 读取某个行业的「适用场景」列表。
 * 语言包里存的是数组，t() 只能取单条消息，必须 tm 取出再逐项 rt 转字符串。
 * government 的键结构与其他行业不同（它在语言包里是字符串标签而非对象），
 * 场景单独放在 governmentScenarios 下，这里统一兼容。
 */
function readScenarios(key) {
  const path =
    key === "government"
      ? "home.solutions.governmentScenarios"
      : `home.solutions.${key}.scenarios`;

  const list = tm(path);
  return Array.isArray(list) ? list.map((item) => rt(item)) : [];
}

// 行业解决方案数据。用函数而不是模块级常量：文案要在渲染时取当前语言，
// 模块顶层求值会把它钉死在首屏语言上，切到英文/繁体后这一块仍是中文。
export function buildIndustrySolutions() {
  const solutions = [
    {
      key: "ecommerce",
      label: t("home.solutions.ecommerce.label"),
      title: t("home.solutions.ecommerce.title"),
      subtitle: t("home.solutions.ecommerce.features"),
      description: t("home.solutions.ecommerce.description"),
      points: [
        t("home.solutions.ecommerce.points.operationsOptimization"),
        t("home.solutions.ecommerce.points.dataAnalyticsAndMining"),
        t("home.solutions.ecommerce.points.paymentLinkCoordination"),
        t("home.solutions.securityProtection"),
      ],
      image: "/img/website/solutions/ecommerce.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#165DFF",
      accentSoft: "rgba(22, 93, 255, 0.12)",
    },
    {
      key: "game",
      label: t("home.solutions.game.label"),
      title: t("home.solutions.game.title"),
      subtitle: t("home.solutions.gaming.features"),
      description: t("home.solutions.game.description"),
      points: [
        t("home.solutions.game.points.elasticResourceScheduling"),
        t("home.solutions.game.points.lowLatencyAccessOptimization"),
        t("home.solutions.game.points.eventPeakCapacity"),
        t("home.solutions.game.points.nodeDisasterRecoveryAndMonitoring"),
      ],
      image: "/img/website/solutions/game.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#2563EB",
      accentSoft: "rgba(37, 99, 235, 0.12)",
    },
    {
      key: "security",
      label: t("home.solutions.security.label"),
      title: t("home.solutions.security.title"),
      subtitle: t("home.solutions.security.features"),
      description: t("home.solutions.security.description"),
      points: [
        t("home.solutions.security.points.identityAndAccessIsolation"),
        t("home.solutions.security.points.logAuditingAndTracing"),
        t("home.solutions.security.points.securityPolicyOrchestration"),
        t("home.solutions.security.points.anomalousAccessProtection"),
      ],
      image: "/img/website/solutions/security.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#165DFF",
      accentSoft: "rgba(22, 93, 255, 0.12)",
    },
    {
      key: "website",
      label: t("home.solutions.website.label"),
      title: t("home.solutions.website.title"),
      subtitle: t("home.solutions.finance.features"),
      description: t("home.solutions.website.description"),
      points: [
        t("home.solutions.website.points.fastSiteProvisioning"),
        t("home.solutions.website.points.performanceAndStabilityOptimization"),
        t("home.solutions.website.points.multiSiteHostingCoordination"),
        t("home.solutions.website.points.registrationAndOperationsSupport"),
      ],
      image: "/img/website/solutions/website.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#1D4ED8",
      accentSoft: "rgba(29, 78, 216, 0.12)",
    },
    {
      key: "finance",
      label: t("home.solutions.finance.label"),
      title: t("home.solutions.finance.title"),
      subtitle: t("home.solutions.overseas.features"),
      description: t("home.solutions.finance.description"),
      points: [
        t("home.solutions.finance.points.clearBillingAndInvoicing"),
        t(
          "home.solutions.finance.points.coreResourceHighAvailabilityDeployment",
        ),
        t("home.solutions.finance.points.criticalActionAuditTrail"),
        t("home.solutions.finance.points.complianceScenarioSupport"),
      ],
      image: "/img/website/solutions/finance.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#1E40AF",
      accentSoft: "rgba(30, 64, 175, 0.12)",
    },
    {
      key: "go-global",
      label: t("home.solutions.goGlobal.label"),
      title: t("home.solutions.goGlobal.title"),
      subtitle: t("home.solutions.global.features"),
      description: t("home.solutions.goGlobal.description"),
      points: [
        t("home.solutions.globalNodeAccess"),
        t("home.solutions.crossRegionLinkOptimization"),
        t("home.solutions.unifiedMultiRegionScheduling"),
        t("home.solutions.overseasBusinessDelivery"),
      ],
      image: "/img/website/solutions/go-global.svg",
      productPath: "/products",
      consultPath: "/help",
      // #0EA5E9 在白底 CTA 文字上对比度 2.77（axe serious），加深到 sky-700 达标
      accent: "#0369A1",
      accentSoft: "rgba(14, 165, 233, 0.12)",
    },
    {
      key: "government",
      label: t("home.solutions.government"),
      title: t("home.solutions.governmentEnterpriseCloud"),
      subtitle: t("home.solutions.resource.features"),
      description: t("home.solutions.governmentSolutionDescription"),
      points: [
        t("home.solutions.unifiedPlanningAndDelivery"),
        t("home.solutions.tieredPermissionsAndProcessControl"),
        t("home.solutions.documentedDeliveryManagement"),
        t("home.solutions.longTermOperationsAndSupport"),
      ],
      image: "/img/website/solutions/government.svg",
      productPath: "/products",
      consultPath: "/help",
      accent: "#1D4ED8",
      accentSoft: "rgba(29, 78, 216, 0.12)",
    },
  ];

  return Object.freeze(
    solutions.map((solution) =>
      Object.freeze({
        ...solution,
        // government 的场景键是 governmentScenarios，其余是 <key>.scenarios
        scenariosKey: solution.key,
        scenarios: Object.freeze(
          readScenarios(
            solution.key === "government" ? "government" : solution.key,
          ),
        ),
        points: Object.freeze([...solution.points]),
      }),
    ),
  );
}

/** 按 key 取单个行业方案；找不到返回 undefined */
export function findIndustrySolution(key) {
  return buildIndustrySolutions().find((item) => item.key === key);
}
