import { cloneDeep } from 'lodash-es';
import { defineStore } from 'pinia';
import {
  ArticleIcon,
  ChatIcon,
  DashboardIcon,
  ExtensionIcon,
  FileIcon,
  GiftIcon,
  HistoryIcon,
  ServerIcon,
  ShopIcon,
  ToolsIcon,
  UserCircleIcon,
} from 'tdesign-icons-vue-next';
import { shallowRef } from 'vue';
import type { RouteRecordRaw } from 'vue-router';

import { hasPermissionInList } from '@/constants/permissions';
import type { LocalizedTitle } from '@/locales';
import router, { homepageRouterList } from '@/router';
import { registerMenuAliases } from '@/router/menuAlias';
import { store } from '@/store';

interface MenuRouteConfig {
  path: string;
  title?: LocalizedTitle;
  /** 菜单项图标。只有顶层节点会渲染图标（见 MenuContent.vue 的 shouldShowIcon）。 */
  icon?: ReturnType<typeof shallowRef>;
  orderNo?: number;
  showWhenHidden?: boolean;
  /**
   * 该入口「代表」的其它真实路由。
   *
   * 页内 tab 化以后，一组同页面板在侧栏只剩一个入口，但其它面板的 URL 仍是合法深链
   * （书签直接打开 /admin/logs/api 之类）。把这些路径列进来，侧栏访问到旧链接时
   * 仍然高亮这个入口，而不是整条侧栏一个都不亮。
   *
   * 注意：不要把其它菜单入口的路径写进来——两个入口同时高亮比不高亮更糟。
   */
  altPaths?: string[];
}
type MenuNodeConfig = string | MenuRouteConfig | MenuGroupConfig;

interface MenuGroupConfig {
  path: string;
  title: LocalizedTitle;
  icon?: ReturnType<typeof shallowRef>;
  orderNo?: number;
  /**
   * 该分组由插件提供能力时才显示（键名与后端 App\Support\OptionalFeature 一致）。
   *
   * 插件规范不允许插件自己注册菜单，所以这类页面必须托管在核心；核心于是要负责
   * 「插件不在就别显示入口」——否则停用/卸载插件后侧栏留着一个点进去全是 404 的菜单。
   */
  requiresFeature?: string;
  children: MenuNodeConfig[];
}

/**
 * 管理端侧栏菜单：顶层是业务对象，叶子是页面。
 *
 * 三条规则（动菜单先看这三条，别只看某一组）：
 *
 * 1. 顶层用业务对象命名，且顶层一律裸名词：商品 / 实例 / 用户 / 财务 / 工单 / 营销 / 站点。
 *    运营类域沿用既有习惯名：数据看板、集成与自动化、系统设置、日志中心。
 *    顶层不再混用「管理 / 配置 / 处理」后缀——同一个侧栏里三种后缀并存，是「看着乱」
 *    的主要来源。中文术语沿用本系统既有说法（商品 / 实例 / 工单 / 财务 / 营销 / 站点 /
 *    系统 / 日志），不生造词。
 * 2. 叶子少的域直接平铺，不套二级分组；叶子多到一屏扫不过来才按业务簇分一层。
 *    同一页面的多个面板**不再是多个叶子**：页内有了 tab 条以后，侧栏只留 1 个入口，
 *    其余面板的 URL 作为深链保留（书签不 404），但不占侧栏位置。
 *    当前：商品 5、系统设置 4、用户 4、工单 3、数据看板 2；财务 5（订单 1 + 账单与充值 2
 *    + 自助退款 2）、营销 5（优惠券 2 + 推广 2 + 代理折扣）、站点 6、集成与自动化 3、
 *    日志中心 3（日志查询 1 + 保留与归档 2）。
 * 3. 任何分组都不许只剩 1 个子节点：单子分组只是多一次点击。只剩一个页面的域，
 *    顶层直接作叶子（见「实例」，点一次就到）。
 *
 * 二级分组标题同样只用名词短语：订单 / 账单与充值 / 自助退款 / 优惠券 / 推广 /
 * 内容 / 通知与接口 / 插件 / 日志查询 / 保留与归档，不加「管理」「配置」。
 *
 * `/admin/menu/...` 只是菜单节点的 key，不是真实路由；真实路由仍在 router/modules/admin，
 * 历史链接与权限码不受菜单层级影响。
 */
const ADMIN_MENU_GROUPS: MenuNodeConfig[] = [
  {
    path: '/admin/menu/data-dashboard',
    title: { zh_CN: '数据看板', en_US: 'Dashboard' },
    icon: shallowRef(DashboardIcon),
    orderNo: 0,
    children: [
      // 登录落地页就是仪表盘。放第一位，权限由 dashboard.view 把关。
      {
        path: '/admin/dashboard',
        title: { zh_CN: '仪表盘', en_US: 'Dashboard' },
      },
      {
        path: '/admin/finance/new-customers',
        title: { zh_CN: '新客户日报', en_US: 'New Customers' },
        showWhenHidden: true,
      },
    ],
  },
  {
    // 原「商品管理」只是把 4 个主数据页包了一层，「上游供应」只有供应商一个页面：
    // 两者一起平铺成 5 个叶子，全部两次点击可达。
    path: '/admin/menu/product-config',
    title: { zh_CN: '商品', en_US: 'Catalog' },
    icon: shallowRef(ShopIcon),
    orderNo: 10,
    children: [
      '/admin/products',
      '/admin/products/traffic-packages',
      '/admin/specs',
      '/admin/cpu-models',
      '/admin/products/suppliers',
    ],
  },
  {
    // 实例是独立业务（开通、到期、续费、控制台），且只有一个页面：
    // 顶层直接作叶子，点一次就到，不再「实例管理 → 实例」多绕一层。
    path: '/admin/services',
    title: { zh_CN: '实例', en_US: 'Instances' },
    icon: shallowRef(ServerIcon),
    orderNo: 20,
  },
  {
    // 「客户管理」「会员权益」两个子分组一起平铺：会员等级本来只有 1 个页面。
    path: '/admin/menu/user-management',
    title: { zh_CN: '用户', en_US: 'Users' },
    icon: shallowRef(UserCircleIcon),
    orderNo: 30,
    children: [
      '/admin/users',
      '/admin/users/verification',
      // 实名费用设置（免费次数 / 重试费）是独立页面，但页内还没有切到它的 tab：
      // 菜单里给入口，否则这项功能只能手输地址。等页面加上 tab 后再删掉这一项。
      {
        path: '/admin/users/verification/manage',
        title: { zh_CN: '实名设置', en_US: 'Verification Setup' },
      },
      '/admin/member-levels',
    ],
  },
  {
    path: '/admin/menu/finance',
    title: { zh_CN: '财务', en_US: 'Finance' },
    icon: shallowRef(FileIcon),
    orderNo: 40,
    children: [
      {
        // 4 种订单口径已是页内 tab 条：侧栏只留 1 个入口，
        // /normal、/renewals、/upgrades 仍是合法深链（页内靠 meta.orderTab 解析并高亮）。
        // 不再套「订单」子分组——子分组只有 1 个子节点等于白多一次点击。
        path: '/admin/finance/orders',
        title: { zh_CN: '订单', en_US: 'Orders' },
        altPaths: ['/admin/finance/orders/normal', '/admin/finance/orders/renewals', '/admin/finance/orders/upgrades'],
      },
      // 代客下单是写操作（替客户建单），单独一个入口；权限是 order.manage，
      // 只有查看权限的角色看不到它（菜单按权限过滤，不会出现点进去 403 的死入口）。
      { path: '/admin/orders/create', title: { zh_CN: '代客下单', en_US: 'Place Order' } },
      {
        path: '/admin/menu/finance/accounting-management',
        title: { zh_CN: '账单与充值', en_US: 'Billing' },
        children: [
          '/admin/finance/invoices',
          { path: '/admin/finance/recharges', title: { zh_CN: '充值记录', en_US: 'Recharges' } },
          // 资金流水是"每一笔钱怎么动"的总账，与账单（应收）、充值（实收）是三件不同的事。
          { path: '/admin/finance/ledger', title: { zh_CN: '资金流水', en_US: 'Ledger' } },
          // 开票管理是税务发票，与账单（应收）不同：账单是"该收多少"，开票是"开出税务票据"。
          { path: '/admin/finance/tax-invoices', title: { zh_CN: '开票管理', en_US: 'Tax Invoices' } },
        ],
      },
      // 经营报表三张：产品收入 / 年度收入 / 收入排名。页内是 tab 条，侧栏只留 1 个入口，
      // 另外两个路径仍是合法深链（页内靠 meta.reportTab 解析并高亮）。
      {
        path: '/admin/finance/product-income',
        title: { zh_CN: '经营报表', en_US: 'Reports' },
        altPaths: ['/admin/finance/annual-revenue', '/admin/finance/revenue-ranking'],
      },
      {
        // 自助退款台账：能力来自 addons/auto_refund 插件，页面托管在核心。
        // 整组带 requiresFeature——插件未启用/已卸载时这组消失（嵌套分组同样走
        // buildMenuGroup 的功能开关判定），财务分组下的其它子分组不受影响。
        path: '/admin/menu/finance/auto-refund',
        title: { zh_CN: '自助退款', en_US: 'Auto Refund' },
        requiresFeature: 'auto_refund',
        children: [
          {
            path: '/admin/auto-refund/applications',
            title: { zh_CN: '退款申请', en_US: 'Refund Applications' },
          },
          {
            path: '/admin/auto-refund/product-rules',
            title: { zh_CN: '退款商品策略', en_US: 'Product Refund Rules' },
          },
        ],
      },
    ],
  },
  {
    // 「工单管理」子分组也是纯包装：工单列表、传递设置、预回复设置直接平铺。
    path: '/admin/menu/ticket-processing',
    title: { zh_CN: '工单', en_US: 'Support' },
    icon: shallowRef(ChatIcon),
    orderNo: 50,
    children: ['/admin/tickets', '/admin/ticket-delivery-rules', '/admin/ticket-pre-reply-settings'],
  },
  {
    path: '/admin/menu/marketing-promotion',
    title: { zh_CN: '营销', en_US: 'Marketing' },
    icon: shallowRef(GiftIcon),
    orderNo: 60,
    children: [
      {
        path: '/admin/menu/marketing-promotion/coupons',
        title: { zh_CN: '优惠券', en_US: 'Coupons' },
        children: ['/admin/coupons', '/admin/coupon-campaigns'],
      },
      {
        // 推广 3 个面板（概览 / 奖励记录 / 提现审核）已是页内 tab 条：侧栏只留 1 个入口。
        // /rewards 与 /withdrawals 仍是合法深链；/referral-settings 是另一个页面（设置中心），
        // 不属于本页 tab，故仍单独一项，分组因此没退化成一个子节点。
        path: '/admin/menu/marketing-promotion/referral-management',
        title: { zh_CN: '推广', en_US: 'Referral' },
        children: [
          {
            path: '/admin/referral',
            altPaths: ['/admin/referral/rewards', '/admin/referral/withdrawals'],
          },
          '/admin/referral-settings',
        ],
      },
      // 代理折扣只有一个页面：提成策略单独一项，不再套「代理折扣」子分组。
      { path: '/admin/agent-discounts', title: { zh_CN: '代理折扣', en_US: 'Discounts' } },
    ],
  },
  {
    path: '/admin/menu/site-content',
    title: { zh_CN: '站点', en_US: 'Site' },
    icon: shallowRef(ArticleIcon),
    orderNo: 70,
    children: [
      // 「站点配置」子分组拆掉：站点信息 / 首页轮播 / 商品展示都是站点自身的外观与信息。
      { path: '/admin/site-info', title: { zh_CN: '站点信息', en_US: 'Site Info' } },
      { path: '/admin/site-hero', title: { zh_CN: '首页轮播', en_US: 'Site Hero' } },
      { path: '/admin/product-display', title: { zh_CN: '商品展示', en_US: 'Display' } },
      {
        path: '/admin/menu/site-content/content-management',
        title: { zh_CN: '内容', en_US: 'Content' },
        children: ['/admin/content/notices', '/admin/content/help', '/admin/content/media-library'],
      },
      {
        // 邮件模板 / 短信模板 / API 目录已是页内 tab 条：侧栏只留 1 个入口，
        // 另两个路径仍是合法深链（页内靠 ?panel= / ?tab= 解析并高亮）。
        // 子分组拆掉：「通知与接口」现在只有 1 个入口，再包一层等于白多一次点击。
        path: '/admin/notifications',
        title: { zh_CN: '通知与接口', en_US: 'Notifications' },
        altPaths: ['/admin/notifications/sms-templates', '/admin/notifications/api-directory'],
      },
    ],
  },
  {
    // 从「系统设置」拆出来：集成插件、自动化、开放接口都是「跟外部系统对接 + 让它自动跑」，
    // 与「系统设置」（员工、角色、数据库、缓存）不是一类事情；拆开后系统设置的叶子
    // 从 13 个降到 4 个，「系统设置 + 日志中心」原本集中了 26 个叶子（占侧栏四成），
    // 现在分散到 4 个顶层组，单组最多 13 个。
    path: '/admin/menu/integration-automation',
    title: { zh_CN: '集成与自动化', en_US: 'Integrations' },
    icon: shallowRef(ExtensionIcon),
    orderNo: 80,
    children: [
      {
        // 7 个插件域已是页内 tab 条：侧栏只留 1 个入口（人机验证），
        // 其余 6 个路径仍是合法深链（页内靠 ?domain= / meta.pluginDomain 解析并高亮）。
        // 子分组拆掉：收口后「插件」只有一个入口，再包一层等于白多一次点击。
        path: '/admin/integration-plugins/captcha',
        title: { zh_CN: '插件', en_US: 'Plugins' },
        altPaths: [
          '/admin/integration-plugins/verification',
          '/admin/integration-plugins/payment',
          '/admin/integration-plugins/mail',
          '/admin/integration-plugins/sms',
          '/admin/integration-plugins/upstream',
          '/admin/integration-plugins/addons',
        ],
      },
      // 自动化、开放接口都只有一个页面：单子分组拆成直挂叶子。
      { path: '/admin/automation', title: { zh_CN: '自动化策略', en_US: 'Automation' } },
      { path: '/admin/open-api', title: { zh_CN: '开放接口', en_US: 'Open API' } },
      { path: '/admin/oauth-providers', title: { zh_CN: '第三方登录', en_US: 'OAuth Sign-in' } },
    ],
  },
  {
    path: '/admin/menu/system-settings',
    title: { zh_CN: '系统设置', en_US: 'Settings' },
    icon: shallowRef(ToolsIcon),
    orderNo: 90,
    children: [
      // 「权限管理」「数据库与缓存」两个子分组各只有 2 个页面：平铺后 4 项全部两次点击可达。
      '/admin/system/staff',
      '/admin/system/roles',
      '/admin/system/database',
      '/admin/system/redis',
    ],
  },
  {
    path: '/admin/menu/log-center',
    title: { zh_CN: '日志中心', en_US: 'Logs' },
    icon: shallowRef(HistoryIcon),
    orderNo: 100,
    children: [
      {
        // 11 个日志面板已是页内 tab 条（10 种日志 + 定时任务）：侧栏只留 1 个「日志查询」入口。
        // 其余 10 个路径仍是合法深链（页内靠 route.query.tab / meta.logTab 解析并高亮），
        // 只是不再占侧栏位置。子分组拆掉：收口后只剩 1 个入口，再包一层等于白多一次点击。
        path: '/admin/logs/system',
        title: { zh_CN: '日志查询', en_US: 'Log Search' },
        altPaths: [
          '/admin/logs/runtime',
          '/admin/logs/admin-logins',
          '/admin/logs/api',
          '/admin/logs/sms',
          '/admin/logs/email',
          '/admin/logs/tasks',
          '/admin/logs/gateway',
          '/admin/logs/upstream',
          '/admin/logs/upstream-uploads',
          '/admin/logs/schedules',
        ],
      },
      {
        // 日志归档原来没有任何菜单入口，只能手输 /admin/log-archive，和日志清理一起归到这里
        path: '/admin/menu/log-center/log-retention',
        title: { zh_CN: '保留与归档', en_US: 'Retention' },
        children: ['/admin/logs/cleanup', '/admin/log-archive'],
      },
    ],
  },
];

export const usePermissionStore = defineStore('permission', {
  state: () => ({
    whiteListRouters: ['/admin/login'] as string[],
    routers: [] as RouteRecordRaw[],
    removeRoutes: [] as RouteRecordRaw[],
    asyncRoutes: [] as RouteRecordRaw[],
    routesBuilt: false,
  }),
  actions: {
    async initRoutes(permissions: string[] = [], features: Record<string, boolean> = {}) {
      const accessedRouters = this.asyncRoutes;

      // 菜单展示业务分组；真实路由仍使用 homepageRouterList 注册，不改变历史路径。
      this.routers = buildGroupedMenuRouters(
        cloneDeep([...homepageRouterList, ...accessedRouters] as RouteRecordRaw[]),
        permissions,
        features,
      );
      // 被收进页内 tab 条的旧路径 → 侧栏保留入口，供 getActive() 换算高亮项。
      // 只登记真正出现在侧栏里的菜单项：没权限而没建出来的入口不该被高亮。
      registerMenuAliases(collectMenuAliases(this.routers));
      // 在菜单只展示动态路由和首页
      // this.routers = [...homepageRouterList, ...accessedRouters];
      // 在菜单只展示动态路由
      // this.routers = [...accessedRouters];
    },
    async buildAsyncRoutes(permissions: string[] = [], features: Record<string, boolean> = {}) {
      try {
        this.asyncRoutes = [];
        this.routesBuilt = true;
        await this.initRoutes(permissions, features);
        return this.asyncRoutes;
      } catch (error) {
        throw new Error("Can't build routes", { cause: error });
      }
    },
    async restoreRoutes() {
      // 不需要在此额外调用initRoutes更新侧边导肮内容，在登录后asyncRoutes为空会调用
      this.asyncRoutes.forEach((item) => {
        if (item.name) {
          router.removeRoute(item.name);
        }
      });
      this.asyncRoutes = [];
      this.routesBuilt = false;
    },
  },
});

export function getPermissionStore() {
  return usePermissionStore(store);
}

function buildGroupedMenuRouters(routes: RouteRecordRaw[], permissions: string[], features: Record<string, boolean>) {
  return routes.flatMap((route) => {
    if (route.path !== '/admin') return route;

    const children = Array.isArray(route.children) ? route.children : [];
    const routeMap = buildAdminRouteMap(children);
    // 顶层既可以是分组，也可以是直接指向页面的叶子（例如「实例」）。
    return ADMIN_MENU_GROUPS.map((node, index) => buildMenuNode(node, routeMap, permissions, index, features)).filter(
      (node): node is RouteRecordRaw => Boolean(node),
    );
  });
}

function buildAdminRouteMap(adminChildren: RouteRecordRaw[]) {
  const routeMap = new Map<string, RouteRecordRaw>();
  adminChildren.forEach((child) => {
    const fullPath = resolveAdminChildPath(child.path);
    routeMap.set(fullPath, {
      ...child,
      path: fullPath,
    });
  });

  return routeMap;
}

function buildMenuGroup(
  group: MenuGroupConfig,
  routeMap: Map<string, RouteRecordRaw>,
  permissions: string[],
  siblingIndex: number,
  features: Record<string, boolean>,
): RouteRecordRaw | null {
  // 分组级功能开关：插件没装/没启用时整组不出现，避免留下点进去 404 的死入口
  if (group.requiresFeature && features[group.requiresFeature] !== true) {
    return null;
  }

  const groupChildren = group.children
    .map((child, index) => buildMenuNode(child, routeMap, permissions, index, features))
    .filter((item): item is RouteRecordRaw => Boolean(item));
  const redirect = findFirstMenuLeafPath(groupChildren);

  if (!redirect) {
    return null;
  }

  return {
    path: group.path,
    redirect,
    meta: {
      title: group.title,
      ...(group.icon ? { icon: group.icon } : {}),
      orderNo: group.orderNo ?? siblingIndex,
    },
    children: groupChildren,
  };
}

function buildMenuNode(
  node: MenuNodeConfig,
  routeMap: Map<string, RouteRecordRaw>,
  permissions: string[],
  siblingIndex: number,
  features: Record<string, boolean>,
): RouteRecordRaw | null {
  const config = normalizeMenuNode(node);

  if (isMenuGroupConfig(config)) {
    return buildMenuGroup(config, routeMap, permissions, siblingIndex, features);
  }

  const route = routeMap.get(config.path);
  if (!route || !canAccessMenuRoute(route, permissions)) {
    return null;
  }

  return applyMenuRouteOverrides(route, config, siblingIndex);
}

function normalizeMenuNode(child: MenuNodeConfig): MenuRouteConfig | MenuGroupConfig {
  return typeof child === 'string' ? { path: child } : child;
}

function isMenuGroupConfig(config: MenuRouteConfig | MenuGroupConfig): config is MenuGroupConfig {
  return Array.isArray((config as MenuGroupConfig).children);
}

function applyMenuRouteOverrides(route: RouteRecordRaw, config: MenuRouteConfig, siblingIndex: number): RouteRecordRaw {
  return {
    ...route,
    meta: {
      ...route.meta,
      ...(config.title ? { title: config.title } : {}),
      ...(config.icon ? { icon: config.icon } : {}),
      ...(config.showWhenHidden ? { hidden: false } : {}),
      ...(config.altPaths?.length ? { altPaths: [...config.altPaths] } : {}),
      orderNo: config.orderNo ?? siblingIndex,
    },
  };
}

function findFirstMenuLeafPath(routes: RouteRecordRaw[]): string | undefined {
  for (const route of routes) {
    if (Array.isArray(route.children) && route.children.length > 0) {
      const childPath = findFirstMenuLeafPath(route.children);
      if (childPath) return childPath;
      continue;
    }

    return String(route.path);
  }

  return undefined;
}

function resolveAdminChildPath(path: RouteRecordRaw['path']) {
  const rawPath = String(path);
  if (rawPath.startsWith('/')) return rawPath;
  return `/admin/${rawPath}`.replace(/\/+/g, '/');
}

function canAccessMenuRoute(route: RouteRecordRaw, permissions: string[]) {
  const permission = route.meta?.permission;
  if (typeof permission !== 'string' || permission === '') return true;

  return hasPermissionInList(permissions, permission);
}

/**
 * 从已建好的菜单树里收集「入口 → 别名路径」。
 *
 * 只收真正进了侧栏的菜单项（构建失败的、没权限的不会出现在树里），
 * 所以别名表不会把高亮指向一个看不见的入口。
 *
 * 入参用结构类型而不是 RouteRecordRaw[]：pinia 的 state 解包后类型与 RouteRecordRaw
 * 不完全一致，这里只关心 path / meta.altPaths / children 三个字段。
 */
function collectMenuAliases(routes: ReadonlyArray<MenuTreeLike>): Array<{ path: string; altPaths: string[] }> {
  const pairs: Array<{ path: string; altPaths: string[] }> = [];

  const walk = (list: ReadonlyArray<MenuTreeLike>) => {
    for (const route of list) {
      const altPaths = (route.meta as { altPaths?: string[] } | undefined)?.altPaths;
      if (Array.isArray(altPaths) && altPaths.length > 0) {
        pairs.push({ path: String(route.path), altPaths });
      }
      if (Array.isArray(route.children) && route.children.length > 0) walk(route.children as MenuTreeLike[]);
    }
  };
  walk(routes);

  return pairs;
}

interface MenuTreeLike {
  path: string | symbol;
  meta?: unknown;
  children?: unknown;
}
