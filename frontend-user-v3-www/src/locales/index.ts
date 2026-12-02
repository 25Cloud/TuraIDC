import elementEn from "element-plus/es/locale/lang/en";
import elementZhCn from "element-plus/es/locale/lang/zh-cn";
import elementZhTw from "element-plus/es/locale/lang/zh-tw";
import elementZhHk from "element-plus/es/locale/lang/zh-hk";
import { computed } from "vue";
import type { I18nOptions } from "vue-i18n";
import { createI18n } from "vue-i18n";
import {
  SUPPORTED_LOCALES,
  applyDocumentLang,
  localeStorageKey,
  resolveInitialLocale,
} from "@turaidc/shared/locale";
import type { SupportedLocale } from "@turaidc/shared/locale";

// 存储 key 与另两端统一到 turaidc-locale 前缀，并按应用区分
// （管理端 / 控制台同域部署时共用 key 会互相覆盖语言偏好）。
export const localeConfigKey = localeStorageKey("www");

// 支持四语言：简体中文 / 繁體中文（台灣）/ 繁體中文（香港）/ English。
// 语言名称取各词条的 lang 字段（语言名用自身语言显示，不做翻译）。
export const supportedLocales = SUPPORTED_LOCALES;
export type { SupportedLocale };

const elementLocaleMap = {
  zh_CN: elementZhCn,
  zh_TW: elementZhTw,
  zh_HK: elementZhHk,
  en_US: elementEn,
};

// 语言包用静态导入而不是 import.meta.glob：glob 是 Vite 专有 API，node 单测里
// 直接 import 语言包（例如 seoLandingPages 的数据文件）会报 glob is not a function。
// 四种语言本来就 eager 全量加载，静态导入与 glob(eager:true) 产物等价，且多运行时可用。
import enUS from "./lang/en_US.json" with { type: "json" };
import zhCN from "./lang/zh_CN.json" with { type: "json" };
import zhHK from "./lang/zh_HK.json" with { type: "json" };
import zhTW from "./lang/zh_TW.json" with { type: "json" };

const langModules: Record<string, { default: Record<string, unknown> }> = {
  // 语言选择器的显式展示顺序：简体中文、English、繁體中文（台灣）、繁體中文（香港）。
  // langList / langCode 都按这里的插入顺序生成；此前按 import 顺序排列，
  // English 恒排第一，与「简中优先」的产品口径不符。
  "./lang/zh_CN.json": { default: zhCN },
  "./lang/en_US.json": { default: enUS },
  "./lang/zh_TW.json": { default: zhTW },
  "./lang/zh_HK.json": { default: zhHK },
};

const langCode: SupportedLocale[] = [];
const messages: I18nOptions["messages"] = {};
interface LanguageOption {
  content: string;
  value: SupportedLocale;
}

const langList: LanguageOption[] = [];

Object.entries(langModules).forEach(([file, module]) => {
  const code = file.match(/\.\/lang\/([^.]+)\.json$/)?.[1] as
    SupportedLocale | undefined;
  if (!code || !supportedLocales.includes(code)) return;
  langCode.push(code);
  messages[code] = {
    ...module.default,
    componentsLocale: elementLocaleMap[code],
  };
  langList.push({ content: String(module.default.lang ?? code), value: code });
});

export { langCode };

// 首屏语言：显式选择 > 浏览器偏好 > 默认简体中文。
// 此前完全不看浏览器偏好，海外访客首屏一律是中文。
// shared/locale 内部已处理 SSR（无 window 时回落默认）与隐私模式的存储异常，
// 归一化规则与后端 SetLocale 中间件一致。
function getInitialLocale(): SupportedLocale {
  return resolveInitialLocale({ storageKey: localeConfigKey });
}

// 与另两端对齐：首帧就把 <html lang> 设成实际语言。
// 原先只有 useLocale() 被调用时才设置，挂在布局里的组件晚于首帧执行。
applyDocumentLang(getInitialLocale());

export const i18n = createI18n({
  legacy: false,
  locale: getInitialLocale(),
  fallbackLocale: "zh_CN",
  messages,
  globalInjection: true,
});

export const languageList = computed(() => langList);
// tm/rt 用于读取语言包里的数组（如行业方案的适用场景列表）：
// t() 只处理单条消息，数组必须先 tm 取出再逐项 rt 转成字符串。
export const { t, tm, rt } = i18n.global;
export default i18n;
