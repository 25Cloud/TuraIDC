<template>
  <div>
    <template v-for="item in list" :key="item.path">
      <template v-if="!item.children || !item.children.length || item.meta?.single">
        <a-menu-item v-if="getHref(item)" :key="String(getPath(item))" @click="openHref(getHref(item)[0])">
          <template v-if="shouldShowIcon(item)" #icon>
            <component :is="menuIcon(item)" class="arco-icon"></component>
          </template>
          {{ renderMenuTitle(item.title) }}
        </a-menu-item>
        <a-menu-item v-else :key="String(getPath(item))" @click="router.push(item.path)">
          <template v-if="shouldShowIcon(item)" #icon>
            <span
              v-if="props.sectioned && item.path === '/client/services'"
              class="arco-icon side-server-icon"
              aria-hidden="true"
            />
            <component :is="menuIcon(item)" v-else class="arco-icon" />
          </template>
          {{ renderMenuTitle(item.title) }}
          <span v-if="getMenuBadge(item)" class="menu-badge-dot">{{ getMenuBadge(item) }}</span>
        </a-menu-item>
      </template>
      <a-menu-item-group
        v-else-if="props.sectioned"
        :title="renderMenuTitle(item.title)"
        role="group"
        :aria-label="renderMenuTitle(item.title)"
      >
        <menu-content :nav-data="item.children" :level="props.level + 1" sectioned />
      </a-menu-item-group>
      <a-sub-menu v-else :key="item.path" :title="renderMenuTitle(item.title)">
        <template v-if="shouldShowIcon(item)" #icon>
          <component :is="menuIcon(item)" class="arco-icon"></component>
        </template>
        <menu-content v-if="item.children" :nav-data="item.children" :level="props.level + 1" />
      </a-sub-menu>
    </template>
  </div>
</template>
<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';

import { useNoticeReadStatus } from '@/domains/content/useNoticeReadStatus';
import type { LocalizedTitle } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { getActive } from '@/router';
import { useUserStore } from '@/store';
import type { MenuRoute } from '@/types/interface';

import { visibleMenuRoutes } from './menuRoutes';

type ListItemType = MenuRoute;

const props = withDefaults(
  defineProps<{
    navData?: MenuRoute[];
    level?: number;
    sectioned?: boolean;
  }>(),
  {
    navData: () => [],
    level: 0,
  },
);

const active = computed(() => getActive());
const router = useRouter();

const { locale } = useLocale();

const userStore = useUserStore();

const list = computed(() => visibleMenuRoutes(props.navData, userStore.features));

// 路由 meta.icon 一律传图标组件（router/modules 里全部是 shallowRef(XxxIcon)）。
// 字符串图标名不再支持：不按名称远程加载图标 sprite，避免首屏额外第三方请求，因此直接渲染不到东西而不是回落。
const menuIcon = (item: ListItemType) => (typeof item.icon === 'string' ? null : item.icon);

const shouldShowIcon = (item: ListItemType) => {
  return (props.sectioned || props.level === 0) && !!item.icon;
};

const renderMenuTitle = (title?: LocalizedTitle) => {
  if (!title) return '';
  return title[locale.value as keyof LocalizedTitle] || title.zh_CN || '';
};

const getHref = (item: MenuRoute) => {
  const { frameSrc, frameBlank } = item.meta;
  if (frameSrc && frameBlank) {
    return frameSrc.match(/(https?):\/\/([\w.-]+)(?:\/\S*)?/);
  }
  return null;
};

const getPath = (item: ListItemType) => {
  const activeLevel = active.value.split('/').length;
  const pathLevel = item.path.split('/').length;
  if (activeLevel > pathLevel && active.value.startsWith(item.path)) {
    return active.value;
  }

  if (active.value === item.path) {
    return active.value;
  }

  return item.meta?.single ? item.redirect : item.path;
};

const openHref = (url: string) => {
  window.open(url, '_blank', 'noopener,noreferrer');
};

const { unreadCount } = useNoticeReadStatus();
const getMenuBadge = (item: ListItemType): number => {
  if (item.path === '/client/notices' && unreadCount.value > 0) return unreadCount.value;
  return 0;
};
</script>
<style scoped lang="less">
.side-server-icon {
  width: 1em;
  height: 1em;
  background: currentColor;
  mask: url('@/assets/sidebar-server.svg') center / contain no-repeat;
}

.menu-badge-dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 16px;
  height: 16px;
  padding: 0 4px;
  margin-left: auto;
  color: #fff;
  background: rgb(var(--red-6));
  border-radius: 8px;
  font-size: 10px;
  line-height: 1;
}
</style>
