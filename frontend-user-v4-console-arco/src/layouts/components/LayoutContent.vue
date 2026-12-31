<template>
  <a-layout :class="`${prefix}-layout`">
    <a-tabs
      v-if="settingStore.isUseTabsRouter"
      type="card"
      editable
      :show-add-button="false"
      hide-content
      :class="`${prefix}-layout-tabs-nav`"
      :active-key="route.path"
      :style="{ position: 'sticky', top: 0, width: '100%' }"
      @change="(value) => handleChangeCurrentTab(String(value))"
      @delete="handleRemove"
    >
      <a-tab-pane v-for="(routeItem, index) in tabRouters" :key="routeItem.path" :closable="!routeItem.isHome">
        <template #title>
          <a-dropdown
            trigger="contextMenu"
            position="bl"
            :popup-style="{ minWidth: '128px' }"
            :popup-visible="activeTabPath === routeItem.path"
            @popup-visible-change="(visible) => (activeTabPath = visible ? routeItem.path : '')"
          >
            <span
              :draggable="!routeItem.isHome"
              @dragstart="draggedPath = routeItem.path"
              @dragover.prevent
              @drop.prevent="handleDragend(routeItem.path)"
              @dragend="draggedPath = ''"
            >
              <template v-if="!routeItem.isHome">{{ renderTitle(routeItem.title) }}</template>
              <icon-home v-else :aria-label="renderTitle(routeItem.title)" />
            </span>
            <template #content>
              <a-doption @click="handleRefresh(routeItem, index)"
                ><icon-refresh />{{ t('layout.tagTabs.refresh') }}</a-doption
              >
              <a-doption v-if="index > 1" @click="handleCloseAhead(routeItem.path, index)"
                ><icon-arrow-left />{{ t('layout.tagTabs.closeLeft') }}</a-doption
              >
              <a-doption v-if="index < tabRouters.length - 1" @click="handleCloseBehind(routeItem.path, index)"
                ><icon-arrow-right />{{ t('layout.tagTabs.closeRight') }}</a-doption
              >
              <a-doption v-if="tabRouters.length > 2" @click="handleCloseOther(routeItem.path, index)"
                ><icon-close-circle />{{ t('layout.tagTabs.closeOther') }}</a-doption
              >
            </template>
          </a-dropdown>
        </template>
      </a-tab-pane>
    </a-tabs>
    <!-- 所有控制台页面共用提示条，充值页展示独立的充值策略 -->
    <account-policy-banner />
    <a-layout-content :class="`${prefix}-content-layout`">
      <l-breadcrumb v-if="settingStore.showBreadcrumb" />
      <l-content />
    </a-layout-content>
  </a-layout>
</template>
<script setup lang="ts">
import { IconArrowLeft, IconArrowRight, IconCloseCircle, IconHome, IconRefresh } from '@arco-design/web-vue/es/icon';
import { computed, nextTick, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { prefix } from '@/config/global';
import type { LocalizedTitle } from '@/locales';
import { t } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { useSettingStore, useTabsRouterStore } from '@/store';
import type { TRouterInfo } from '@/types/interface';

import AccountPolicyBanner from './AccountPolicyBanner.vue';
import LBreadcrumb from './Breadcrumb.vue';
import LContent from './Content.vue';

const route = useRoute();
const router = useRouter();

const settingStore = useSettingStore();
const tabsRouterStore = useTabsRouterStore();
const tabRouters = computed(() => tabsRouterStore.tabRouters.filter((route) => route.isAlive || route.isHome));
const activeTabPath = ref('');
const draggedPath = ref('');

const { locale } = useLocale();

const handleChangeCurrentTab = (path: string) => {
  const { tabRouters } = tabsRouterStore;
  const route = tabRouters.find((i) => i.path === path);
  router.push({ path, query: route.query });
};

const handleRemove = (key: string | number) => {
  const { tabRouters } = tabsRouterStore;
  const index = tabRouters.findIndex((item) => item.path === String(key));
  if (index < 0 || tabRouters[index].isHome) return;
  const nextRouter = tabRouters[index + 1] || tabRouters[index - 1];
  tabsRouterStore.subtractCurrentTabRouter({ path: String(key), routeIdx: index });
  if (String(key) === route.path && nextRouter) router.push({ path: nextRouter.path, query: nextRouter.query });
};

const renderTitle = (title?: LocalizedTitle) => {
  if (!title) return '';
  return title[locale.value as keyof LocalizedTitle] || title.zh_CN || '';
};
const handleRefresh = (route: TRouterInfo, routeIdx: number) => {
  tabsRouterStore.toggleTabRouterAlive(routeIdx);
  nextTick(() => {
    tabsRouterStore.toggleTabRouterAlive(routeIdx);
    router.replace({ path: route.path, query: route.query });
  });
  activeTabPath.value = '';
};
const handleCloseAhead = (path: string, routeIdx: number) => {
  tabsRouterStore.subtractTabRouterAhead({ path, routeIdx });

  handleOperationEffect('ahead', routeIdx);
};
const handleCloseBehind = (path: string, routeIdx: number) => {
  tabsRouterStore.subtractTabRouterBehind({ path, routeIdx });

  handleOperationEffect('behind', routeIdx);
};
const handleCloseOther = (path: string, routeIdx: number) => {
  tabsRouterStore.subtractTabRouterOther({ path, routeIdx });

  handleOperationEffect('other', routeIdx);
};

// 处理非当前路由操作的副作用
const handleOperationEffect = (type: 'other' | 'ahead' | 'behind', routeIndex: number) => {
  const currentPath = router.currentRoute.value.path;
  const { tabRouters } = tabsRouterStore;

  const currentIdx = tabRouters.findIndex((i) => i.path === currentPath);
  // 存在三种情况需要刷新当前路由
  // 点击非当前路由的关闭其他、点击非当前路由的关闭左侧且当前路由小于触发路由、点击非当前路由的关闭右侧且当前路由大于触发路由
  const needRefreshRouter =
    (type === 'other' && currentIdx !== routeIndex) ||
    (type === 'ahead' && currentIdx < routeIndex) ||
    (type === 'behind' && currentIdx === -1);
  if (needRefreshRouter) {
    const nextRouteIdx = type === 'behind' ? tabRouters.length - 1 : 1;
    const nextRouter = tabRouters[nextRouteIdx];
    router.push({ path: nextRouter.path, query: nextRouter.query });
  }

  activeTabPath.value = '';
};
// 保留原有标签拖动排序，使用真实标签标题的原生拖放事件。
const handleDragend = (targetPath: string) => {
  const { tabRouters } = tabsRouterStore;
  const currentIndex = tabRouters.findIndex((item) => item.path === draggedPath.value);
  const targetIndex = tabRouters.findIndex((item) => item.path === targetPath);
  if (currentIndex < 0 || targetIndex < 0 || tabRouters[currentIndex].isHome || tabRouters[targetIndex].isHome) return;
  [tabRouters[currentIndex], tabRouters[targetIndex]] = [tabRouters[targetIndex], tabRouters[currentIndex]];
  draggedPath.value = '';
};
</script>
