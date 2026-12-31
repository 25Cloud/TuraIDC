import en_US from '@arco-design/web-vue/es/locale/lang/en-us';
import zh_CN from '@arco-design/web-vue/es/locale/lang/zh-cn';
import zh_TW from '@arco-design/web-vue/es/locale/lang/zh-tw';
import { apiMonitorMessages } from '@shared/locale/apiMonitor';
import type { SupportedLocale } from '@turaidc/shared/locale';
import {
  applyDocumentLang,
  DEFAULT_LOCALE,
  localeStorageKey,
  resolveInitialLocale,
  SUPPORTED_LOCALES,
} from '@turaidc/shared/locale';
import { computed } from 'vue';
import type { I18nOptions } from 'vue-i18n';
import { createI18n } from 'vue-i18n';

import zhCNMessages from './lang/zh_CN.json' with { type: 'json' };

// 存储 key 与管理端按应用区分：两者同域部署（子路径）时共用 key 会互相覆盖语言偏好。
export const localeConfigKey = localeStorageKey('console');

// 支持的语言列表，添加新语言时只需在此处添加
export const supportedLocales = SUPPORTED_LOCALES;
export type { SupportedLocale };

// 多语言标题类型，用于路由 meta.title 等场景
export type LocalizedTitle = Partial<Record<SupportedLocale, string>>;

// Arco 没有独立的香港语言包，组件层香港版沿用繁体中文。
export const arcoLocaleMap = { zh_CN, zh_TW, zh_HK: zh_TW, en_US };

// 默认语言（fallback）静态加载：createI18n 同步创建时必须有一份完整语言包，
// 否则模块顶层与首屏渲染阶段的 t() 调用拿不到文案，切换语言瞬间 fallback 也要始终可用。
// 其余三种语言改为动态 import（见 langLoaders）：首屏只加载初始语言。
const FALLBACK_LOCALE: SupportedLocale = DEFAULT_LOCALE;

// 语言切换器展示顺序沿用此前 import.meta.glob 的键序（按文件名排序），
// 避免改动下拉项顺序造成视觉回归。
// label 必须与各语言 JSON 的 lang 字段一致（语言名用自身语言显示，不做翻译）；
// 不能读 JSON：动态语言包在切换前尚未加载，语言名列表必须立即可渲染。
const langList: Array<{ label: string; value: SupportedLocale }> = [
  { label: 'English', value: 'en_US' },
  { label: '简体中文', value: 'zh_CN' },
  { label: '繁體中文（香港）', value: 'zh_HK' },
  { label: '繁體中文（台灣）', value: 'zh_TW' },
];

export const langCode: SupportedLocale[] = langList.map((item) => item.value);

interface LangMessagesModule {
  default: Record<string, unknown>;
}

// 语言包加载器：zh_CN 走静态 import（fallback 兜底），其余按需拆 chunk。
// 动态 import 的 with type 属性既满足浏览器/Node 的 JSON 模块要求，
// 也让 Vite 把每种语言拆成独立 chunk。
const langLoaders: Record<SupportedLocale, () => Promise<LangMessagesModule>> = {
  zh_CN: () => Promise.resolve({ default: zhCNMessages as Record<string, unknown> }),
  en_US: () => import('./lang/en_US.json', { with: { type: 'json' } }),
  zh_TW: () => import('./lang/zh_TW.json', { with: { type: 'json' } }),
  zh_HK: () => import('./lang/zh_HK.json', { with: { type: 'json' } }),
};

// 首屏语言：显式选择 > 浏览器偏好 > 默认简体中文。
// 原来的实现是 navigator.languages[0].replace(/-/g,'_') 后精确比对，
// en-GB、zh-Hant-HK 这类常见标签全部落空，等于没有生效；
// 且只看第一项，偏好列表里前面是不支持语言时不会往后找。
// 归一化规则收敛在 shared/locale，与后端 SetLocale 中间件同一套语义。
const initialLocale = resolveInitialLocale({ storageKey: localeConfigKey });

// index.html 写死 zh-CN，切换语言后不更新会让无障碍与 SEO 仍按中文理解页面
applyDocumentLang(initialLocale);

// 开放接口监控文案不进各端大语言包（shared 组件自取），随当前语言注入 i18n。
function buildLocaleMessages(locale: SupportedLocale, pack: Record<string, unknown>): Record<string, unknown> {
  return {
    ...pack,
    apiMonitor: apiMonitorMessages[locale],
  };
}

// 显式注解为 I18nOptions["messages"]：内联对象字面量会让 createI18n 的泛型
// 把 Locale/Schema 推断成 zh_CN 单语言的窄类型，导致 setLocaleMessage 报错。
const initialMessages: I18nOptions['messages'] = {
  [FALLBACK_LOCALE]: buildLocaleMessages(
    FALLBACK_LOCALE,
    zhCNMessages as Record<string, unknown>,
  ) as I18nOptions['messages'][string],
};

export const i18n = createI18n({
  legacy: false,
  locale: initialLocale,
  fallbackLocale: FALLBACK_LOCALE,
  messages: initialMessages,
  globalInjection: true,
});

const loadedLocales = new Set<SupportedLocale>([FALLBACK_LOCALE]);
const localeLoadingTasks = new Map<SupportedLocale, Promise<void>>();

async function injectLocale(locale: SupportedLocale): Promise<void> {
  const messagesModule = await langLoaders[locale]();

  i18n.global.setLocaleMessage(
    locale,
    buildLocaleMessages(locale, messagesModule.default as Record<string, unknown>) as I18nOptions['messages'][string],
  );
  loadedLocales.add(locale);
}

// 确保某语言的消息包已注入 i18n：已加载直接返回，并发调用共享同一加载任务。
// 失败返回 false 且不抛出（清掉缓存后可重试），调用方据此回退当前语言并提示。
export async function ensureLocaleMessages(locale: SupportedLocale): Promise<boolean> {
  if (loadedLocales.has(locale)) return true;

  const existing = localeLoadingTasks.get(locale);
  if (existing) {
    try {
      await existing;
      return true;
    } catch {
      return false;
    }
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

// 初始语言不是 zh_CN 时，在应用挂载前把对应语言包注入完成（main.ts 会 await）。
// 失败时 main.ts 把 locale 回退到 zh_CN，保证 <html lang> 与实际文案一致。
export const initialLocaleReady: Promise<boolean> =
  initialLocale === FALLBACK_LOCALE ? Promise.resolve(true) : ensureLocaleMessages(initialLocale);

export const languageList = computed(() => langList);
export const { t } = i18n.global;
export default i18n;
