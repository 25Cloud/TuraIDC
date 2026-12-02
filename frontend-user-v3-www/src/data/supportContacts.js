import { t } from "@/locales";

// 文案用 getter 惰性求值：语言包按需加载后，模块顶层执行时可能只有 zh_CN 兜底
// （非 zh_CN 首访在 bootstrap 里异步注入初始语言），顶层固化会把中文文案
// 冻结进英文页面；getter 在组件渲染时求值，且语言切换后自动跟随。
export const DEFAULT_SUPPORT_CONTACTS = Object.freeze({
  get qqGroup() {
    return t("help.support.groupNumberPending");
  },
  // 合作邮箱与服务时间由后台「基础信息」配置（basic.service_email / basic.service_hours）。
  // 未配置时留空并整行隐藏，不再回落到写死的示例邮箱与服务时段。
  email: "",
  hours: "",
  get groupTitle() {
    return t("help.support.groupTitle");
  },
  get groupText() {
    return t("help.support.groupText");
  },
  groupQr: "",
});

function resolveValue(value, fallback) {
  const normalized = String(value ?? "").trim();
  return normalized || fallback;
}

export function buildSupportContacts(config = {}) {
  const contacts = [
    {
      key: "qq-group",
      label: t("help.support.officialQqGroup"),
      value: resolveValue(
        config.service_qq_group ??
          config.serviceQqGroup ??
          config.service_phone ??
          config.servicePhone,
        DEFAULT_SUPPORT_CONTACTS.qqGroup,
      ),
    },
    {
      key: "cooperation-email",
      label: t("help.support.partnershipEmail"),
      value: resolveValue(
        config.service_email ?? config.serviceEmail,
        DEFAULT_SUPPORT_CONTACTS.email,
      ),
    },
    {
      key: "service-hours",
      label: t("help.support.serviceHours"),
      value: resolveValue(
        config.service_hours ?? config.serviceHours,
        DEFAULT_SUPPORT_CONTACTS.hours,
      ),
    },
  ];

  // 未配置的联系方式整行隐藏，避免页脚出现空值行。
  return contacts.filter((item) => item.value !== "");
}
