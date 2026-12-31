<template>
  <nav id="console-navigation" ref="sidebar" :class="sideNavCls" :aria-label="$t('layout.setting.navigationLayout')">
    <button v-if="showLogo" type="button" class="side-nav-brand" :aria-label="siteBranding.siteName" @click="goHome">
      <img v-if="brandLogoSrc" class="client-side-brand__logo" :src="brandLogoSrc" alt="" />
      <span v-else>{{ siteBranding.siteName }}</span>
    </button>
    <h2 v-else-if="!compact" class="side-nav-title">{{ $t('serviceConsole.breadcrumb.userCenter') }}</h2>
    <a-scrollbar outer-class="side-nav-scroll">
      <a-menu
        class="side-nav-menu"
        :theme="theme === 'dark' ? 'dark' : 'light'"
        :selected-keys="[active]"
        :collapsed="compact"
        :auto-scroll-into-view="false"
      >
        <menu-content :nav-data="menu" :sectioned="!compact" />
      </a-menu>
    </a-scrollbar>
    <div v-if="canToggle" class="side-nav-footer">
      <button
        type="button"
        class="side-nav-toggle"
        :aria-label="$t(compact ? 'layout.navigation.expandSidebar' : 'layout.navigation.collapseSidebar')"
        :aria-expanded="!compact"
        @click="settingStore.updateConfig({ isSidebarCompact: !compact })"
      >
        <svg
          viewBox="0 0 20 20"
          width="20"
          height="20"
          fill="none"
          stroke="currentColor"
          stroke-width="1.33"
          aria-hidden="true"
        >
          <path
            d="M8.5 4L15.5 4C16.0523 4 16.5 4.44772 16.5 5L16.5 10L16.5 13L16.5 15C16.5 15.5523 16.0523 16 15.5 16L9.5 16L8.5 16M8.5 4L4.5 4C3.94772 4 3.5 4.44771 3.5 5L3.5 10L3.5 15C3.5 15.5523 3.94772 16 4.5 16L8.5 16M8.5 4L8.5 16"
          />
          <path d="M13.5 8L12 10L13.5 12" stroke-opacity=".9" />
        </svg>
        <span>{{ $t('layout.navigation.collapse') }}</span>
      </button>
    </div>
  </nav>
</template>
<script setup lang="ts">
import type { PropType } from 'vue';
import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import { useSiteBrandingStore } from '@/app/stores/siteBranding';
import { getActive } from '@/router';
import { useSettingStore } from '@/store';
import type { MenuRoute, ModeType } from '@/types/interface';

import MenuContent from './MenuContent.vue';

const { menu, isFixed, theme, compact } = defineProps({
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
  theme: {
    type: String as PropType<ModeType>,
    default: 'light',
  },
  compact: Boolean,
  canToggle: Boolean,
});

const settingStore = useSettingStore();
const siteBranding = useSiteBrandingStore();
const brandLogoSrc = computed(() => siteBranding.clientConsoleIcon || siteBranding.siteLogo);

const active = computed(() => getActive());

const sideNavCls = computed(() => [
  'side-nav-shell',
  {
    'side-nav-shell--fixed': isFixed,
    'side-nav-shell--dark': theme === 'dark',
    'side-nav-shell--compact': compact,
  },
]);

const router = useRouter();
const sidebar = ref<HTMLElement>();

// Arco 挂载后会延迟 500ms 再滚动一次，容易把用户刚滚到的菜单拉回顶部。
function revealSelectedItem() {
  if (compact) return;
  sidebar.value?.querySelector('.arco-menu-item.arco-menu-selected')?.scrollIntoView({
    block: 'nearest',
    inline: 'nearest',
    behavior: 'instant',
  });
}

watch([active, () => compact, () => menu], revealSelectedItem, { flush: 'post' });

onMounted(() => {
  revealSelectedItem();
  siteBranding.fetchSiteConfig();
});

const goHome = () => {
  router.push('/client/dashboard');
};
</script>
<style lang="less" scoped>
.side-nav-shell {
  display: flex;
  flex-direction: column;
  width: var(--fs-sider-width);
  height: calc(100dvh - var(--fs-header-offset));
  overflow: hidden;
  color: var(--fs-nav-ink);
  background: var(--fs-nav-surface);
  box-shadow: inset -1px 0 var(--fs-nav-header-rule);
  font-family: var(--fs-nav-font);
  transition: width var(--fs-sider-motion);

  &--fixed {
    position: fixed;
    top: var(--fs-header-offset);
    left: 0;
    z-index: 9;
  }

  &--dark {
    --fs-nav-ink: #e7edf7;
    --fs-nav-secondary: rgb(231 237 247 / 85%);
    --fs-nav-placeholder: rgb(231 237 247 / 74%);
    --fs-nav-surface: var(--color-menu-dark-bg);
    --fs-nav-hover: rgb(255 255 255 / 6%);
    --fs-sidebar-selected: var(--color-menu-dark-hover);
    --fs-nav-rule: rgb(255 255 255 / 12%);
    --fs-nav-header-rule: var(--fs-nav-rule);
  }

  &--compact .client-side-brand__logo {
    width: 32px;
  }
}

.side-nav-title {
  flex: none;
  margin: 0;
  padding: 13px 18px;
  border-bottom: 1px solid transparent;
  color: inherit;
  font: 600 16px / 24px var(--fs-nav-font);
  white-space: nowrap;
}

// 滚动条浮在菜单留白内，短屏和长屏的行宽保持一致。
.side-nav-scroll {
  flex: 1;
  min-height: 0;

  :deep(.arco-scrollbar-container) {
    height: 100%;
    overflow: hidden auto;
    overscroll-behavior: contain;
  }

  :deep(.arco-scrollbar-track-direction-vertical) {
    width: 8px;
  }

  :deep(.arco-scrollbar-thumb-bar) {
    width: 4px;
    margin: 0 2px;
  }
}

.side-nav-shell .side-nav-menu {
  width: 100%;
  height: auto;
  background: transparent;
  font-family: inherit;

  :deep(.arco-menu-inner) {
    height: auto;
    padding: 0 8px 8px;
    overflow: visible;
  }

  :deep(.arco-menu-group-title) {
    margin: 0;
    padding: 8px 10px;
    color: var(--fs-nav-placeholder);
    background: transparent;
    cursor: default;
    font-size: 12px;
    font-weight: 600;
    line-height: 20px;
  }

  :deep(.arco-menu-group + .arco-menu-group) {
    margin-top: 4px;
  }
  :deep(.arco-menu-indent-list) {
    display: none;
  }

  :deep(.arco-menu-item),
  :deep(.arco-menu-pop-header) {
    margin: 0;
    padding: 8px;
    color: var(--fs-nav-ink);
    background: transparent;
    border-radius: 0;
    font-size: 14px;
    font-weight: 400;
    line-height: 20px;
    transition: background-color 300ms ease-in-out;
  }

  :deep(.arco-menu-item:hover),
  :deep(.arco-menu-pop-header:hover) {
    background: var(--fs-nav-hover);
  }

  :deep(.arco-menu-item.arco-menu-selected),
  :deep(.arco-menu-pop-header.arco-menu-selected) {
    color: var(--fs-nav-ink);
    background: var(--fs-sidebar-selected);
    font-weight: 400;
  }

  :deep(.arco-menu-has-icon .arco-menu-icon) {
    display: grid;
    place-items: center;
    width: 20px;
    height: 20px;
    margin-right: 8px;
    color: var(--fs-nav-secondary);
  }

  :deep(.arco-menu-icon .arco-icon) {
    margin: 0;
    color: inherit;
    font-size: 16px;
  }

  &.arco-menu-collapsed {
    :deep(.arco-menu-inner) {
      padding-top: 8px;
    }

    :deep(.arco-menu-item),
    :deep(.arco-menu-pop-header) {
      padding-inline: 14px;
    }
  }
}

.side-nav-brand {
  display: flex;
  align-items: center;
  justify-content: center;
  width: 100%;
  flex: 0 0 var(--fs-header-height);
  padding: 0;
  color: inherit;
  cursor: pointer;
  background: transparent;
  border: 0;
}

.client-side-brand__logo {
  width: 112px;
  height: 32px;
  object-fit: contain;
}

.side-nav-footer {
  flex: none;
  padding: 8px;
  margin-right: 1px;
  border-top: 1px solid var(--fs-nav-rule);
}

.side-nav-toggle {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding: 8px;
  color: inherit;
  background: transparent;
  border: 0;
  cursor: pointer;
  font: 400 14px / 21px var(--fs-nav-font);
  white-space: nowrap;
  transition: background-color 300ms ease-in-out;

  &:hover {
    background: var(--fs-nav-hover);
  }
  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
  }
  svg {
    flex: none;
  }
  span {
    transition: opacity var(--fs-sider-motion);
  }

  &[aria-expanded='false'] {
    padding-inline: 14px;
    height: 37px;

    svg {
      transform: scaleX(-1);
    }

    span {
      position: absolute;
      visibility: hidden;
      opacity: 0;
    }
  }
}

@media (prefers-reduced-motion: reduce) {
  .side-nav-shell .side-nav-menu :deep(.arco-menu-item),
  .side-nav-shell .side-nav-menu :deep(.arco-menu-pop-header),
  .side-nav-toggle {
    transition: none;
  }
}
</style>
