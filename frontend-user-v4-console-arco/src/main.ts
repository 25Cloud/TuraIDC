/* eslint-disable simple-import-sort/imports */
import { DEFAULT_LOCALE, applyDocumentLang } from '@turaidc/shared/locale';
import { createApp } from 'vue';

import App from './App.vue';
import router from './router';
import { getSettingStore, store } from './store';
import i18n, { initialLocaleReady } from './locales';
import { initClientRuntimeConnectionHints } from './app/runtime/network';
import { initClientSessionActivityTracking } from './app/runtime/session';

// 模板组件由 ArcoResolver 按需解析；函数式消息和弹窗需显式加载样式。
import '@arco-design/web-vue/es/message/style/css.js';
import '@arco-design/web-vue/es/modal/style/css.js';
import '@/style/index.less';
// 打印 / 导出 PDF 的跨端共用样式（三端同一份，见文件头注释）
import '@shared/style/print.css';
import './permission';

// 语言包按需加载：首屏只加载初始语言，非 zh_CN 用户在这里等一次动态 chunk 注入。
// 注入失败回退 zh_CN，保证 <html lang> 与首屏文案一致。
async function bootstrap() {
  const localeReady = await initialLocaleReady;
  if (!localeReady) {
    i18n.global.locale.value = DEFAULT_LOCALE;
    applyDocumentLang(DEFAULT_LOCALE);
  }

  const app = createApp(App);

  initClientSessionActivityTracking();
  initClientRuntimeConnectionHints();

  app.use(store);
  app.use(router);
  app.use(i18n);

  // 恢复持久化的主题模式与主题色：pinia persist 已在 store 实例化时恢复 state，
  // 这里把 theme-mode / theme-color 同步到 <html>，保证刷新后仍保持暗色/主题色一致。
  const settingStore = getSettingStore();
  if (settingStore.mode) {
    settingStore.changeMode(settingStore.mode as 'light' | 'dark' | 'auto');
  }
  if (settingStore.brandTheme) {
    settingStore.changeBrandTheme(settingStore.brandTheme as string);
  }

  app.mount('#app');
}

void bootstrap();
