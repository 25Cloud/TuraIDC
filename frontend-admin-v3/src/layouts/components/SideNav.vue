<template>
  <template v-if="settingStore.showSidebar">
    <div
      v-if="isMobile && settingStore.isMobileSidebarVisible"
      :class="`${prefix}-side-nav-mask`"
      @click="closeMobileSidebar"
    ></div>
    <nav :class="sideNavCls" :aria-label="t('common.appName')">
      <t-menu
        :class="menuCls"
        :theme="theme"
        :value="active"
        :collapsed="collapsed"
        :expanded="expanded"
        :expand-mutex="true"
        @change="handleMenuChange"
        @expand="onExpanded"
      >
        <template #logo>
          <button
            v-if="showLogo"
            :class="`${prefix}-side-nav-logo-wrapper`"
            type="button"
            :aria-label="t('common.appName')"
            @click="goHome"
          >
            <img :src="logoImg" :class="logoCls" :style="logoStyle" alt="" />
          </button>
        </template>
        <menu-content :nav-data="menu" />
        <template #operations>
          <a
            :class="versionCls"
            :href="repositoryUrl"
            target="_blank"
            rel="noopener noreferrer"
            :title="t('common.repository')"
          >
            <!-- 名称后面带一个不换行空格：侧栏是 flex 布局，光靠 gap 一旦被覆盖
                 就会粘成「TuraIDCv0.5.3」，文字之间必须本身有间隔 -->
            <span v-if="!collapsed">{{ t('common.appName') }}&nbsp;</span>
            <span>v{{ appVersion }}</span>
          </a>
        </template>
      </t-menu>
      <div :class="`${prefix}-side-nav-placeholder${collapsed ? '-hidden' : ''}`"></div>
    </nav>
  </template>
</template>
<script setup lang="ts">
import type { MenuValue } from 'tdesign-vue-next';
import type { CSSProperties, PropType } from 'vue';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import logoFull from '@/assets/logo.png';
import logoMini from '@/assets/logo-mini.png';
import { prefix } from '@/config/global';
import { t } from '@/locales';
import { getActive } from '@/router';
import { useSettingStore } from '@/store';
import type { MenuRoute, ModeType } from '@/types/interface';

import pgk from '../../../package.json';

const { menu, showLogo, isFixed, layout, theme, isCompact } = defineProps({
  menu: {
    type: Array as PropType<MenuRoute[]>,
    default: (): MenuRoute[] => [],
  },
  showLogo: {
    type: Boolean as PropType<boolean>,
    default: true,
  },
  isFixed: {
    type: Boolean as PropType<boolean>,
    default: true,
  },
  layout: {
    type: String as PropType<string>,
    default: '',
  },
  headerHeight: {
    type: String as PropType<string>,
    default: '64px',
  },
  theme: {
    type: String as PropType<ModeType>,
    default: 'light',
  },
  isCompact: {
    type: Boolean as PropType<boolean>,
    default: false,
  },
});

/**
 * 系统版本号：构建期由 vite.config.ts 从 docs/internal/changelog.md 注入。
 * package.json 只作为 define 缺失时的兜底（例如被别的工具直接加载本组件）。
 */
const appVersion = (typeof __APP_VERSION__ === 'string' && __APP_VERSION__) || pgk.version;

/** 项目开源仓库：侧栏底部的版本号链接到这里，方便使用者找到源码与更新。 */
const repositoryUrl = 'https://github.com/25Cloud/TuraIDC';
import MenuContent from './MenuContent.vue';

const MIN_POINT = 992 - 1;
const MOBILE_POINT = 768;

const router = useRouter();
const settingStore = useSettingStore();
const isMobile = ref(false);

const collapsed = computed(() => (isMobile.value ? false : settingStore.isSidebarCompact));

const active = computed(() => getActive());

const expanded = ref<MenuValue[]>([]);

const getExpanded = () => {
  const path = getActive();
  // 优先精确匹配菜单叶子（跨分组同级前缀路由如 /admin/products 与
  // /admin/products/suppliers 不会互相误展开）；无精确项（隐藏路由）时回退前缀匹配。
  const result =
    findExactMenuBranch(menu as MenuRoute[], path) ||
    findExpandedByMenu(menu as MenuRoute[], path) ||
    fallbackExpanded(path);

  expanded.value = result;
};

watch(
  () => active.value,
  () => {
    getExpanded();
  },
);

const onExpanded = (value: MenuValue[]) => {
  const openedMenus = value.filter((item) => !hasMenuValue(expanded.value, item));
  const latestOpenedMenu = openedMenus.at(-1);

  if (latestOpenedMenu) {
    expanded.value = findExpandedMenuBranch(menu as MenuRoute[], latestOpenedMenu) || [latestOpenedMenu];
    return;
  }

  expanded.value = removeClosedMenuDescendants(menu as MenuRoute[], value, expanded.value);
};

const sideMode = computed(() => {
  return theme === 'dark';
});
const sideNavCls = computed(() => {
  return [
    `${prefix}-sidebar-layout`,
    {
      [`${prefix}-sidebar-compact`]: isCompact,
      [`${prefix}-sidebar-mobile`]: isMobile.value,
      [`${prefix}-sidebar-mobile-open`]: isMobile.value && settingStore.isMobileSidebarVisible,
    },
  ];
});
const logoCls = computed(() => {
  return [
    `${prefix}-side-nav-logo-${collapsed.value ? 't' : 'tdesign'}-logo`,
    {
      [`${prefix}-side-nav-dark`]: sideMode.value,
    },
  ];
});
const versionCls = computed(() => {
  return [
    `${prefix}-side-nav-version`,
    {
      [`${prefix}-side-nav-dark`]: sideMode.value,
    },
  ];
});
const menuCls = computed(() => {
  return [
    `${prefix}-side-nav`,
    {
      [`${prefix}-side-nav-no-logo`]: !showLogo,
      [`${prefix}-side-nav-no-fixed`]: !isFixed,
      [`${prefix}-side-nav-mix-fixed`]: layout === 'mix' && isFixed,
    },
  ];
});

const autoCollapsed = () => {
  const mobile = window.innerWidth <= MOBILE_POINT;
  const isCompact = !mobile && window.innerWidth <= MIN_POINT;

  isMobile.value = mobile;
  settingStore.updateConfig({
    isSidebarCompact: isCompact,
    isMobileSidebarVisible: mobile ? settingStore.isMobileSidebarVisible : false,
  });
};

onMounted(() => {
  getExpanded();
  autoCollapsed();

  window.addEventListener('resize', autoCollapsed);
});

onUnmounted(() => {
  window.removeEventListener('resize', autoCollapsed);
});

const goHome = () => {
  closeMobileSidebar();
  // 左上角 logo 回官网首页（VITE_PUBLIC_SITE_URL 是四端独立部署下的官网地址约定）；
  // 未配置或就在官网本域时退回管理端仪表盘。
  const siteUrl = String(import.meta.env.VITE_PUBLIC_SITE_URL || '').trim();
  if (siteUrl !== '' && !window.location.origin.startsWith(siteUrl)) {
    window.location.href = siteUrl;
    return;
  }
  router.push('/admin/dashboard');
};

const logoImg = computed(() => (collapsed.value ? logoMini : logoFull));
const logoStyle = computed<CSSProperties>(() => ({
  height: collapsed.value ? '24px' : '28px',
  width: 'auto',
  objectFit: 'contain',
  display: 'block',
}));

/**
 * 精确匹配：返回 activePath 对应菜单叶子（path 完全相等）的祖先链。
 * 与 findExpandedByMenu 的前缀匹配不同，避免同级前缀路由（如
 * /admin/products 与 /admin/products/suppliers）互相误展开。
 */
function findExactMenuBranch(list: MenuRoute[], activePath: string, parents: MenuValue[] = []): MenuValue[] | null {
  for (const item of list || []) {
    const currentPath = String(item.path);
    if (currentPath === activePath) {
      return parents;
    }

    const childResult = findExactMenuBranch(item.children || [], activePath, [...parents, currentPath]);
    if (childResult) return childResult;
  }

  return null;
}

function findExpandedByMenu(list: MenuRoute[], activePath: string, parents: MenuValue[] = []): MenuValue[] | null {
  for (const item of list || []) {
    const currentPath = String(item.path);
    if (isRouteMatch(currentPath, activePath)) {
      // 前缀命中分组（隐藏子路由场景）：继续深入找最深匹配的祖先链；
      // 子级无更深命中时展开本分组，避免返回空数组导致上层分组不展开。
      if (item.children && item.children.length > 0) {
        const childResult = findExpandedByMenu(item.children, activePath, [...parents, currentPath]);
        return childResult ?? [...parents, currentPath];
      }

      // 叶子精确命中：无需展开自身，返回祖先链。
      return parents;
    }

    const childResult = findExpandedByMenu(item.children || [], activePath, [...parents, currentPath]);
    if (childResult) return childResult;
  }

  return null;
}

function isRouteMatch(routePath: string, activePath: string) {
  return activePath === routePath || activePath.startsWith(`${routePath}/`);
}

function fallbackExpanded(path: string) {
  const parts = path.split('/').slice(1);
  return parts.map((_, index) => `/${parts.slice(0, index + 1).join('/')}`);
}

function findExpandedMenuBranch(list: MenuRoute[], target: MenuValue, parents: MenuValue[] = []): MenuValue[] | null {
  for (const item of list || []) {
    const currentPath = String(item.path);
    const branch = [...parents, currentPath];

    if (isSameMenuValue(currentPath, target)) return branch;

    const childResult = findExpandedMenuBranch(item.children || [], target, branch);
    if (childResult) return childResult;
  }

  return null;
}

function removeClosedMenuDescendants(list: MenuRoute[], nextExpanded: MenuValue[], previousExpanded: MenuValue[]) {
  const closedMenus = previousExpanded.filter((item) => !hasMenuValue(nextExpanded, item));

  if (!closedMenus.length) return nextExpanded;

  return nextExpanded.filter(
    (item) => !closedMenus.some((closedItem) => isDescendantMenuValue(list, item, closedItem)),
  );
}

function isDescendantMenuValue(list: MenuRoute[], target: MenuValue, ancestor: MenuValue) {
  const branch = findExpandedMenuBranch(list, target) || [];
  return branch.slice(0, -1).some((item) => isSameMenuValue(item, ancestor));
}

function hasMenuValue(list: MenuValue[], target: MenuValue) {
  return list.some((item) => isSameMenuValue(item, target));
}

function isSameMenuValue(left: MenuValue, right: MenuValue) {
  return String(left) === String(right);
}

function closeMobileSidebar() {
  if (!isMobile.value || !settingStore.isMobileSidebarVisible) return;
  settingStore.updateConfig({
    isMobileSidebarVisible: false,
  });
}

function handleMenuChange() {
  closeMobileSidebar();
}
</script>
<style lang="less" scoped></style>
