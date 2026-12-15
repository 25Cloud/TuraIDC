import elementZhCn from "element-plus/es/locale/lang/zh-cn";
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

// 默认语言（fallback）静态加载：createI18n 同步创建时必须有一份完整语言包，
// 否则模块顶层的 t() 调用（router / siteBranding / request 等 24 处）拿不到文案；
// 任何语言切换瞬间 fallback 也始终可用，不会出现未译键。
// 其余三种语言改为动态 import（见 localeLoaders）：首屏只加载初始语言，
// 其余语言切换时按需注入 —— locales chunk 从四语言全量约 260KB 降到约 75KB。
import zhCN from "./lang/zh_CN.json" with { type: "json" };

const FALLBACK_LOCALE: SupportedLocale = "zh_CN";

// 语言切换器显式展示顺序：简体中文、English、繁體中文（台灣）、繁體中文（香港）。
// content 必须与各语言 JSON 的 lang 字段保持一致（由 tests/locales.test.mjs 守护），
// 这里不能读 JSON：动态语言包在切换前尚未加载，语言名列表必须立即可渲染。
interface LanguageOption {
  content: string;
  value: SupportedLocale;
}

const langList: LanguageOption[] = [
  { content: "简体中文", value: "zh_CN" },
  { content: "English", value: "en_US" },
  { content: "繁體中文（台灣）", value: "zh_TW" },
  { content: "繁體中文（香港）", value: "zh_HK" },
];

const langCode: SupportedLocale[] = langList.map((item) => item.value);

export { langCode };

// 语言包加载器：zh_CN 走静态 import（fallback 兜底），其余按需拆 chunk。
//
// 非默认语言都通过 lang/*.pack.js 包装模块加载，而不是直接动态 import JSON：
// 动态 JSON import 带 import attribute 在开发服务器下会被浏览器按 MIME 拒绝
// （dev 把 JSON 当 ESM 返回 text/javascript，而 type:"json" 强制要求 JSON MIME），
// 语言包注入失败后 bootstrap 静默回退 zh_CN，英文/繁体访客在 dev 下全站中文。
// 由包装模块做静态 JSON import 既能通过 dev，也保持每语言一个独立 chunk。
const localeLoaders: Record<
  SupportedLocale,
  () => Promise<{ default: Record<string, unknown> }>
> = {
  zh_CN: () => Promise.resolve({ default: zhCN }),
  en_US: () => import("./lang/en_US.pack.js"),
  zh_TW: () => import("./lang/zh_TW.pack.js"),
  zh_HK: () => import("./lang/zh_HK.pack.js"),
};

// Element Plus 组件文案跟随语言包按需加载（每种仅几 KB，不值得提前）。
// elementLocaleMap 为 i18n 护栏约定结构（backend I18nLocaleConsistencyTest 断言
// 「elementLocaleMap = { zh_CN … zh_TW … zh_HK … en_US }」四语言齐全），
// 因此这里不用 Record 类型注解（注解里的 `=>` 会让护栏正则失配），保持纯对象字面量。
const elementLocaleMap = {
  zh_CN: () => Promise.resolve({ default: elementZhCn }),
  zh_TW: () => import("element-plus/es/locale/lang/zh-tw"),
  zh_HK: () => import("element-plus/es/locale/lang/zh-hk"),
  en_US: () => import("element-plus/es/locale/lang/en"),
};
const elementLocaleLoaders: Record<
  SupportedLocale,
  () => Promise<{ default?: unknown }>
> = elementLocaleMap;

const loadedLocales = new Set<SupportedLocale>([FALLBACK_LOCALE]);
const localeLoadingTasks = new Map<SupportedLocale, Promise<void>>();

async function injectLocale(locale: SupportedLocale): Promise<void> {
  const [messagesModule, elementLocaleModule] = await Promise.all([
    localeLoaders[locale](),
    elementLocaleLoaders[locale](),
  ]);
  const componentsLocale =
    (elementLocaleModule as { default?: unknown }).default ??
    elementLocaleModule;

  i18n.global.setLocaleMessage(locale, {
    ...(messagesModule.default as Record<string, unknown>),
    componentsLocale,
  } as I18nOptions["messages"][string]);
  loadedLocales.add(locale);
}

// 确保某语言的消息包已注入 i18n：已加载直接返回，并发调用共享同一加载任务。
// 失败返回 false 且不抛出（清掉缓存后可重试），调用方据此回退当前语言并提示。
export async function ensureLocaleMessages(
  locale: SupportedLocale,
): Promise<boolean> {
  if (loadedLocales.has(locale)) return true;

  const existing = localeLoadingTasks.get(locale);
  if (existing) {
    await existing;
    return true;
  }

  const task = injectLocale(locale).catch((error) => {
    localeLoadingTasks.delete(locale);
    throw error;
  });
  localeLoadingTasks.set(locale, task);

  try {
    await task;
    return true;
  } catch {
    return false;
  }
}

// 首屏语言：显式选择 > 浏览器偏好 > 默认简体中文。
// shared/locale 内部已处理 SSR（无 window 时回落默认）与隐私模式的存储异常，
// 归一化规则与后端 SetLocale 中间件一致。
function getInitialLocale(): SupportedLocale {
  return resolveInitialLocale({ storageKey: localeConfigKey });
}

// 与另两端对齐：首帧就把 <html lang> 设成实际语言。
applyDocumentLang(getInitialLocale());

const initialLocale = getInitialLocale();

// 显式注解为 I18nOptions["messages"]：内联对象字面量会让 createI18n 的泛型把
// Locale/Schema 推断成 zh_CN 单语言的窄类型，导致 setLocaleMessage / locale 赋值报错。
const initialMessages: I18nOptions["messages"] = {
  [FALLBACK_LOCALE]: {
    ...zhCN,
    componentsLocale: elementZhCn,
  },
};

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: FALLBACK_LOCALE,
  messages: initialMessages,
  globalInjection: true,
});

// 初始语言不是 zh_CN 时，在应用挂载前把对应语言包注入完成（bootstrap 会 await）。
// 失败时 bootstrap 把 locale 回退到 zh_CN，保证 <html lang> 与实际文案一致。
export const initialLocaleReady: Promise<boolean> =
  initialLocale === FALLBACK_LOCALE
    ? Promise.resolve(true)
    : ensureLocaleMessages(initialLocale);

export const languageList = computed(() => langList);
// tm/rt 用于读取语言包里的数组（如行业方案的适用场景列表）：
// t() 只处理单条消息，数组必须先 tm 取出再逐项 rt 转成字符串。
export const { t, tm, rt } = i18n.global;
export default i18n;
