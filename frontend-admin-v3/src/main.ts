/* eslint-disable simple-import-sort/imports */
import { DEFAULT_LOCALE, applyDocumentLang } from '@turaidc/shared/locale';
import { injectSiteAnalyticsCode } from '@turaidc/shared/runtime';
import { createApp } from 'vue';

import App from './App.vue';
import { initAdminSessionActivityTracking, initAdminSessionCrossTabGuard } from './app/runtime/session';
import { siteApi } from './api/site';
import router from './router';
import { getSettingStore, store } from './store';
import i18n, { initialLocaleReady } from './locales';

// TDesign 组件按需引入（见 vite.config.ts 的 unplugin-vue-components + TDesignResolver），
// 不再全量 app.use(TDesign)；函数式插件（MessagePlugin/DialogPlugin）仍从主入口按名导入。
// 样式显式加载两类：
// 1) 函数式插件（Message/Dialog）与弹层基座（Popup/Loading）样式（官方推荐兜底）；
// 2) 全局 token/reset 基座：TDesign 组件样式只声明 var(--td-*)，设计令牌、reset 与
//    动画类统一定义在 es/style/index.css（实测缺失会导致全站颜色与布局塌陷），
//    组件样式本身由 esm 组件 JS 按需携带——勿把该文件误当「全量组件样式」删除。
import 'tdesign-vue-next/es/message/style/index.css';
import 'tdesign-vue-next/es/dialog/style/index.css';
import 'tdesign-vue-next/es/popup/style/index.css';
import 'tdesign-vue-next/es/loading/style/index.css';
import 'tdesign-vue-next/es/style/index.css';
import '../../theme.css';
import '@/style/index.less';
// 打印 / 导出 PDF 的跨端共用样式（三端同一份，见文件头注释）
import '@shared/style/print.css';
import './permission';

// 语言包按需加载：首屏只加载初始语言，非 zh_CN 管理员在这里等一次动态 chunk 注入。
// 注入失败回退 zh_CN，保证 <html lang> 与首屏文案一致。
async function bootstrap() {
  const localeReady = await initialLocaleReady;
  if (!localeReady) {
    i18n.global.locale.value = DEFAULT_LOCALE;
    applyDocumentLang(DEFAULT_LOCALE);
  }

  const app = createApp(App);

  initAdminSessionActivityTracking();
  initAdminSessionCrossTabGuard();

  // 站长统计代码：管理端也注入（设置留空则无任何影响），失败静默。
  // SSR 通道已注入的页面靠 meta[name=site-analytics] 标记去重。
  // 用 Promise.resolve 起链：siteApi.analytics() 若同步抛（请求封装未就绪等），
  // 不在 promise 链上的异常会中断整个 bootstrap 让页面白屏，catch 接不住。
  void Promise.resolve()
    .then(() => siteApi.analytics())
    .then((response): void => {
      injectSiteAnalyticsCode(String(response?.code ?? ''));
    })
    .catch((): void => undefined);

  app.use(store);
  app.use(router);
  app.use(i18n);

  // 恢复持久化的主题模式与主题色：pinia persist 在 store 实例化时恢复 state，
  // 这里把 theme-mode / theme-color 同步到 <html>，避免刷新后丢失暗色与主题色。
  const settingStore = getSettingStore();
  if (settingStore.mode) {
    settingStore.changeMode(settingStore.mode as 'light' | 'dark' | 'auto');
  }
  if (settingStore.brandTheme) {
    settingStore.changeBrandTheme(settingStore.brandTheme as string);
  }

  // 管理端固定跟随站点的品牌主色与圆角，与对外官网保持同一套品牌视觉。
  // 站点配置接口失败时不阻断使用：上面已用本地持久化的值兜底。
  void siteApi
    .config()
    .then((config) => {
      settingStore.applySiteBrandTokens({
        color: config?.brand_primary_color,
        radius: config?.brand_radius,
      });
    })
    .catch(() => {
      // 忽略：沿用构建期默认色
    });

  app.mount('#app');
}

void bootstrap();
