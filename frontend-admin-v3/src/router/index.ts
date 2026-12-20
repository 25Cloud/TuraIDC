import { isObject, uniq } from 'lodash-es';
import { watch } from 'vue';
import type { RouteRecordRaw } from 'vue-router';
import { createRouter, createWebHashHistory, createWebHistory } from 'vue-router';

import type { LocalizedTitle } from '@/locales';
import { i18n, t } from '@/locales';

import { resolveMenuActivePath } from './menuAlias';

const env = import.meta.env.MODE || 'development';

// 导入homepage相关固定路由
const homepageModules = import.meta.glob('./modules/**/homepage.ts', { eager: true });
const routeModules = import.meta.glob('./modules/**/*.ts', { eager: true });
const auxiliaryModules = Object.fromEntries(
  Object.entries(routeModules).filter(([key]) => !key.endsWith('/homepage.ts') && !key.includes('/modules/admin/')),
);

// 其他固定路由
const defaultRouterList: Array<RouteRecordRaw> = [
  {
    path: '/admin/login',
    name: 'login',
    component: () => import('@/pages/login/index.vue'),
  },
  {
    path: '/',
    redirect: '/admin/login',
  },
  {
    // 历史/手输的 /login 不是真实路由，会落到下面的 404；先把它归位到规范登录页。
    // 不归位时，在 /login 上用 Passkey 登录成功后会被守卫弹回 ?redirect=/login，
    // 表现就是「登录成功却看到页面不存在」。
    path: '/login',
    redirect: '/admin/login',
  },
  {
    path: '/admin/403',
    name: 'AdminForbidden',
    component: () => import('@/pages/result/403/index.vue'),
  },
  {
    path: '/:pathMatch(.*)*',
    name: 'NotFound',
    component: () => import('@/pages/result/404/index.vue'),
  },
];
// 存放固定路由
export const homepageRouterList: Array<RouteRecordRaw> = mapModuleRouterList(homepageModules);
export const fixedRouterList: Array<RouteRecordRaw> = mapModuleRouterList(auxiliaryModules);

export const allRoutes = [...homepageRouterList, ...fixedRouterList, ...defaultRouterList];

// 固定路由模块转换为路由
export function mapModuleRouterList(modules: Record<string, unknown>): Array<RouteRecordRaw> {
  const routerList: Array<RouteRecordRaw> = [];
  Object.keys(modules).forEach((key) => {
    const routeModule = modules[key];
    if (isObject(routeModule) && 'default' in routeModule) {
      const route = routeModule.default;
      const routes = Array.isArray(route) ? [...route] : [route];
      routerList.push(...routes);
    }
  });
  return routerList;
}

/**
 *
 * @deprecated 未使用
 */
export const getRoutesExpanded = () => {
  const expandedRoutes: Array<string> = [];

  fixedRouterList.forEach((item) => {
    if (item.meta && item.meta.expanded) {
      expandedRoutes.push(item.path);
    }
    if (item.children && item.children.length > 0) {
      item.children
        .filter((child) => child.meta && child.meta.expanded)
        .forEach((child: RouteRecordRaw) => {
          expandedRoutes.push(item.path);
          expandedRoutes.push(`${item.path}/${child.path}`);
        });
    }
  });
  return uniq(expandedRoutes);
};

export const getActive = (maxLevel = 3): string => {
  // 非组件内调用必须通过Router实例获取当前路由
  const route = router.currentRoute.value;

  if (!route.path) {
    return '';
  }

  // 被收进「页内 tab 条」的旧路径先换算成侧栏保留的那个入口，
  // 否则直接打开 /admin/logs/api 这类深链时侧栏一项都不高亮。
  return resolveMenuActivePath(route.path)
    .split('/')
    .filter((_item: string, index: number) => index <= maxLevel && index > 0)
    .map((item: string) => `/${item}`)
    .join('');
};

const router = createRouter({
  // 演示站用 hash 路由。管理端路由本身带 /admin 前缀，所以 base 仍是 '/'，
  // 静态资源前缀由 Vite base（VITE_BASE_URL=/admin/）负责，两者互不牵连。
  history:
    import.meta.env.VITE_DEMO_MODE === 'true'
      ? createWebHashHistory('/')
      : createWebHistory(env === 'site' ? '/starter/vue-next/' : '/'),
  routes: allRoutes,
  scrollBehavior() {
    return {
      el: '#app',
      top: 0,
      behavior: 'smooth',
    };
  },
});

export default router;

/**
 * 标签页标题：此前无论进到哪个页面，浏览器标签都是 index.html 里写死的「管理后台」，
 * 开多个标签做操作时分不清哪个是商品、哪个是工单。这里按 route.meta.title 生成
 * 「{页面标题} - 管理后台」，取不到标题时回退成「管理后台」。
 */
function resolveRouteTitle(meta: unknown): string {
  const title = (meta as { title?: LocalizedTitle | string } | undefined)?.title;
  if (!title) return '';
  if (typeof title === 'string') return title;

  const locale = String(i18n.global.locale.value);
  return title[locale as keyof LocalizedTitle] || title.zh_CN || title.en_US || '';
}

function applyDocumentTitle(meta: unknown): void {
  const base = t('layout.header.adminConsole');
  const pageTitle = resolveRouteTitle(meta).trim();

  document.title = pageTitle ? `${pageTitle} - ${base}` : base;
}

router.afterEach((to) => {
  applyDocumentTitle(to.meta);
});

// 切语言时不必等下一次导航，标题跟着换
watch(
  () => i18n.global.locale.value,
  () => applyDocumentTitle(router.currentRoute.value.meta),
);
