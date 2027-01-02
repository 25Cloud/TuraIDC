import { reactive, ref } from 'vue';

import type { IntegrationPluginDomain, IntegrationPluginRecord } from '@/api/admin/plugins';

/**
 * 插件页跨组件实例的列表缓存。
 *
 * 管理端 router-view 以 route.fullPath 为 key：切 tab 会换到该域自己的路由路径，组件会重新挂载，
 * 单实例内的缓存无法跨 tab 复用。把按域缓存放到模块级单例后，新实例首屏直接命中
 * 已预热的列表，加载态只用于「整页第一次加载」，切换 tab 不再整块闪一下。
 */
export const integrationPluginCache = {
  lists: reactive<Partial<Record<IntegrationPluginDomain, IntegrationPluginRecord[]>>>({}),
  loaded: reactive<Partial<Record<IntegrationPluginDomain, boolean>>>({}),
  loading: reactive<Partial<Record<IntegrationPluginDomain, boolean>>>({}),
  errors: reactive<Partial<Record<IntegrationPluginDomain, string>>>({}),
  requestSeq: {} as Partial<Record<IntegrationPluginDomain, number>>,
  hasLoadedAny: ref(false),
  lastList: ref<IntegrationPluginRecord[]>([]),
};
