import {
  DEFAULT_LOCALE,
  applyDocumentLang,
  isSupportedLocale,
  writeStoredLocale,
} from "@turaidc/shared/locale";
import { computed, ref } from "vue";

import type { SupportedLocale } from "@/locales/index";
import { ensureLocaleMessages, i18n, localeConfigKey } from "@/locales/index";

export function useLocale() {
  const locale = computed({
    get: () => i18n.global.locale.value,
    set: (val: string) => {
      i18n.global.locale.value = val;
    },
  });

  // 语言包按需加载的切换态：加载期间 UI 可显示微转圈并防重入。
  const localeSwitching = ref(false);

  // 切换语言：先按需注入目标语言包（成功才生效），再写存储与 <html lang>。
  // 注入失败返回 false，当前语言保持不变，调用方据此提示用户。
  const changeLocale = async (lang: string): Promise<boolean> => {
    const valid: SupportedLocale = isSupportedLocale(lang)
      ? lang
      : DEFAULT_LOCALE;
    if (valid === i18n.global.locale.value) return true;
    if (localeSwitching.value) return false;

    localeSwitching.value = true;
    try {
      const ready = await ensureLocaleMessages(valid);
      if (!ready) return false;

      locale.value = valid;
      // 存储与 <html lang> 都收敛到 shared/locale，另两端是同一套实现
      writeStoredLocale(localeConfigKey, valid);
      applyDocumentLang(valid);
      return true;
    } finally {
      localeSwitching.value = false;
    }
  };

  // 供 Element Plus 的 config-provider 使用
  const getComponentsLocale = computed(() => {
    const message = i18n.global.getLocaleMessage(
      locale.value,
    ) as unknown as Record<string, unknown>;
    return message.componentsLocale;
  });

  applyDocumentLang(locale.value as SupportedLocale);

  return { changeLocale, localeSwitching, getComponentsLocale, locale };
}
