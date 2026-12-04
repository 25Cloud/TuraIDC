import { applyDocumentLang, DEFAULT_LOCALE, isSupportedLocale, writeStoredLocale } from '@turaidc/shared/locale';
import type { GlobalConfigProvider } from 'tdesign-vue-next';
import { computed, ref } from 'vue';

import type { SupportedLocale } from '@/locales/index';
import { ensureLocaleMessages, i18n, localeConfigKey } from '@/locales/index';
import { useNotificationStore } from '@/store/modules/notification';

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
    const validLang: SupportedLocale = isSupportedLocale(lang) ? lang : DEFAULT_LOCALE;
    if (validLang === i18n.global.locale.value) return true;
    if (localeSwitching.value) return false;

    localeSwitching.value = true;
    try {
      const ready = await ensureLocaleMessages(validLang);
      if (!ready) return false;

      locale.value = validLang;
      // 与首屏读取共用 shared/locale 的存储封装，隐私模式下统一静默失败
      writeStoredLocale(localeConfigKey, validLang);
      applyDocumentLang(validLang);
      // 刷新持久化的翻译数据
      useNotificationStore().refreshMsgData();
      return true;
    } finally {
      localeSwitching.value = false;
    }
  };

  const getComponentsLocale = computed(() => {
    const message = i18n.global.getLocaleMessage(locale.value) as unknown as Record<
      string,
      GlobalConfigProvider | undefined
    >;
    return message.componentsLocale as GlobalConfigProvider;
  });

  return {
    changeLocale,
    localeSwitching,
    getComponentsLocale,
    locale,
  };
}
