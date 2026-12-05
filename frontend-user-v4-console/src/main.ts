/* eslint-disable simple-import-sort/imports */
import { DEFAULT_LOCALE, applyDocumentLang } from '@turaidc/shared/locale';
import { createApp } from 'vue';

import App from './App.vue';
import router from './router';
import { getSettingStore, store } from './store';
import i18n, { initialLocaleReady } from './locales';
import { initClientRuntimeConnectionHints } from './app/runtime/network';
import { initClientSessionActivityTracking } from './app/runtime/session';

// TDesign 组件按需引入（见 vite.config.ts 的 unplugin-vue-components + TDesignResolver），
// 不再全量 app.use(TDesign)。以下两类样式无法被模板自动引入，需显式加载：
// 1) 函数式插件（MessagePlugin / DialogPlugin）渲染的弹层样式；
import 'tdesign-vue-next/es/message/style/index.css';
import 'tdesign-vue-next/es/dialog/style/index.css';
import 'tdesign-vue-next/es/popup/style/index.css';
import 'tdesign-vue-next/es/loading/style/index.css';
// 全局 token/reset 基座：TDesign 组件样式只声明 var(--td-*)，设计令牌、reset 与
// 动画类统一定义在此文件（实测缺失会导致全站颜色与布局塌陷）。组件样式本身已由
// esm 组件 JS 按需携带（esm/<comp>/index.js 自行 import 组件 less），勿把本文件
// 误当「全量组件样式」删除——它只有约 19KB，且不可再减。
import 'tdesign-vue-next/es/style/index.css';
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
