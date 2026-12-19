// 通用声明

// Vue
declare module '*.vue' {
  import type { DefineComponent } from 'vue';

  const component: DefineComponent<object, object, any>;
  export default component;
}

declare type ClassName = { [className: string]: any } | ClassName[] | string;

/**
 * 系统版本号，由 vite.config.ts 的 define 注入。
 * 真源是 docs/internal/changelog.md 的最新版本小节，不是 package.json。
 */
declare const __APP_VERSION__: string;

declare module '*.svg' {
  const CONTENT: string;
  export default CONTENT;
}

declare type Recordable<T = any> = Record<string, T>;
