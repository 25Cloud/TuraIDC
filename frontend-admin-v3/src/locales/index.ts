import type { SupportedLocale } from '@turaidc/shared/locale';
import {
  applyDocumentLang,
  DEFAULT_LOCALE,
  localeStorageKey,
  resolveInitialLocale,
  SUPPORTED_LOCALES,
} from '@turaidc/shared/locale';
import type { DropdownOption } from 'tdesign-vue-next';
import tdesignEnUS from 'tdesign-vue-next/es/locale/en_US';
import tdesignZhCN from 'tdesign-vue-next/es/locale/zh_CN';
import tdesignZhTW from 'tdesign-vue-next/es/locale/zh_TW';
import { computed } from 'vue';
import type { I18nOptions } from 'vue-i18n';
import { createI18n } from 'vue-i18n';

import zhCNMessages from './lang/zh_CN.json' with { type: 'json' };

// 存储 key 从 tdesign 脚手架遗留值换成按应用区分的 key：
// 管理端与控制台同域部署（子路径）时共用 localStorage 会互相覆盖语言偏好。
export const localeConfigKey = localeStorageKey('admin');

export const supportedLocales = SUPPORTED_LOCALES;
export type { SupportedLocale };

// 路由历史数据可能仍带英文标题；类型层兼容旧字段避免批量改动路由表。
export type LocalizedTitle = Partial<Record<SupportedLocale, string>>;

// TDesign 没有独立的香港语言包（只有 zh_TW），香港版复用它。
// 这份映射保持静态引入：四个组件库语言包合计只有十几 KB，
// 组件内置文案（分页、日期选择等）在切换语言的瞬间就必须可用，
// 不值得为它们再加一层异步等待。
const tdesignLocaleMap = {
  zh_CN: tdesignZhCN,
  zh_TW: tdesignZhTW,
  zh_HK: tdesignZhTW,
  en_US: tdesignEnUS,
};

// 默认语言（fallback）静态加载：createI18n 同步创建时必须有一份完整语言包，
// 否则模块顶层与首屏渲染阶段的 t() 调用拿不到文案，切换语言瞬间 fallback 也要始终可用。
// 其余三种语言改为动态 import（见 langLoaders）：首屏只加载初始语言，
// 语言包总量由 4 份全量降到 1 份。
const FALLBACK_LOCALE: SupportedLocale = DEFAULT_LOCALE;

// 语言切换器展示顺序沿用此前 import.meta.glob 的键序（按文件名排序），
// 避免改动下拉项顺序造成视觉回归。
// content 必须与各语言 JSON 的 lang 字段一致（语言名用自身语言显示，不做翻译）；
// 不能读 JSON：动态语言包在切换前尚未加载，语言名列表必须立即可渲染。
const langList: DropdownOption[] = [
  { content: 'English', value: 'en_US' },
  { content: '简体中文', value: 'zh_CN' },
  { content: '繁體中文（香港）', value: 'zh_HK' },
  { content: '繁體中文（台灣）', value: 'zh_TW' },
];

export const langCode: SupportedLocale[] = langList.map((item) => item.value as SupportedLocale);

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
// 归一化与回退规则在 shared/locale 内，与后端 SetLocale 中间件同一套语义，
// 避免界面语言与后端业务消息语言错开。
const initialLocale = resolveInitialLocale({ storageKey: localeConfigKey });

// index.html 里写死的是 zh-CN，切换语言后不更新会让屏幕阅读器与搜索引擎
// 继续按中文理解页面。
applyDocumentLang(initialLocale);

// 显式注解为 I18nOptions["messages"]：内联对象字面量会让 createI18n 的泛型
// 把 Locale/Schema 推断成 zh_CN 单语言的窄类型，导致 setLocaleMessage / locale 赋值报错。
const initialMessages: I18nOptions['messages'] = {
  [FALLBACK_LOCALE]: {
    ...(zhCNMessages as Record<string, unknown>),
    componentsLocale: tdesignLocaleMap[FALLBACK_LOCALE],
  },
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

  i18n.global.setLocaleMessage(locale, {
    ...(messagesModule.default as Record<string, unknown>),
    componentsLocale: tdesignLocaleMap[locale],
  } as I18nOptions['messages'][string]);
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
