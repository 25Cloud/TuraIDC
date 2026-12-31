<template>
  <div class="console-shell" :class="{ 'console-shell--headerless': !hasHeader }" @keydown.esc="onEscape">
    <a class="skip-to-content" href="#main-content" :inert="navOpen">{{ $t('layout.skipToContent') }}</a>
    <a-layout>
      <a-layout-header v-if="hasHeader" class="console-layout-header">
        <layout-header
          :nav-open="navOpen"
          :nav-view="navView"
          @open-navigation="openNavigation"
          @dismiss-navigation="closeNavigation(false)"
        />
      </a-layout-header>
      <a-layout :has-sider="hasSidebar" :inert="navOpen">
        <aside v-if="hasSidebar" class="console-layout-sider" :class="{ 'is-compact': compactSidebar }">
          <layout-side-nav :compact="compactSidebar" :can-toggle="!isTablet" />
        </aside>
        <a-layout-content id="main-content"><layout-content /></a-layout-content>
      </a-layout>
    </a-layout>
    <console-navigation v-if="hasHeader" v-model:view="navView" :visible="navOpen" @close="closeNavigation()" />
    <setting-com />
    <div id="aria-live-region" class="sr-only" aria-live="polite" role="status"></div>
  </div>
</template>
<script setup lang="ts">
import '@/style/layout.less';
import '@/style/console-navigation.less';

import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';

import { useDeviceLayout } from '@/composables/useDeviceLayout';
import { prefix } from '@/config/global';
import { useSettingStore, useTabsRouterStore } from '@/store';

import ConsoleNavigation from './components/ConsoleNavigation.vue';
import LayoutContent from './components/LayoutContent.vue';
import LayoutHeader from './components/LayoutHeader.vue';
import LayoutSideNav from './components/LayoutSideNav.vue';
import type { ConsoleNavigationView } from './components/menuRoutes';
import SettingCom from './setting.vue';

const route = useRoute();
const { isMobile, isTablet } = useDeviceLayout();
const settingStore = useSettingStore();
const tabsRouterStore = useTabsRouterStore();
const hasHeader = computed(() => settingStore.showHeader || isMobile.value);
const hasSidebar = computed(
  () => !isMobile.value && (!hasHeader.value || (settingStore.showSidebar && route.name !== 'ClientDashboard')),
);
const compactSidebar = computed(() => isTablet.value || settingStore.isSidebarCompact);
const navOpen = ref(false);
const navView = ref<ConsoleNavigationView>('all');
let navigationTrigger: HTMLElement | null = null;

function openNavigation(view: ConsoleNavigationView, toggle: boolean) {
  if (navOpen.value) {
    if (toggle && navView.value === view) {
      closeNavigation();
    } else {
      navView.value = view;
      void nextTick(() => document.querySelector<HTMLInputElement>('#console-global-navigation input')?.focus());
    }
    return;
  }
  navigationTrigger = document.activeElement instanceof HTMLElement ? document.activeElement : null;
  navView.value = view;
  navOpen.value = true;
}

function closeNavigation(restoreFocus = true) {
  if (!navOpen.value) return;
  navOpen.value = false;
  if (restoreFocus) {
    void nextTick(() => {
      const trigger = navigationTrigger?.closest('.console-header-bar') ? navigationTrigger : null;
      (trigger || document.querySelector<HTMLElement>('.console-header-menu-toggle'))?.focus();
    });
  }
}

function onEscape(event: KeyboardEvent) {
  if (!navOpen.value) return;
  event.preventDefault();
  closeNavigation();
}

watch(hasHeader, (visible) => {
  if (!visible) closeNavigation(false);
});

const appendNewRoute = () => {
  const {
    path,
    query,
    meta: { title },
    name,
  } = route;
  const titleObj = typeof title === 'string' ? { zh_CN: title, en_US: title } : title;
  tabsRouterStore.appendTabRouterList({ path, query, title: titleObj, name, isAlive: true, meta: route.meta });
};

onMounted(() => {
  appendNewRoute();
});

watch(
  () => route.path,
  () => {
    closeNavigation(false);
    appendNewRoute();
    document.querySelector(`.${prefix}-layout`)?.scrollTo({ top: 0, behavior: 'smooth' });
  },
);
</script>
<style lang="less" scoped>
.console-shell {
  --fs-header-offset: var(--fs-header-height);

  &--headerless {
    --fs-header-offset: 0px;
  }
}

.console-layout-header {
  height: var(--fs-header-height);
  min-height: var(--fs-header-height);
  flex: 0 0 var(--fs-header-height);
}

.console-layout-sider {
  --fs-sider-width: var(--fs-sidebar-width);
  --fs-sider-motion: 200ms cubic-bezier(0.4, 0, 0.2, 1);
  flex: 0 0 var(--fs-sider-width);
  min-width: 0;
  transition: flex-basis var(--fs-sider-motion);

  @media (prefers-reduced-motion: reduce) {
    --fs-sider-motion: 0s;
  }

  &.is-compact {
    --fs-sider-width: 64px;
  }
}
</style>
