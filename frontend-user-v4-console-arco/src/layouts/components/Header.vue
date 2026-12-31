<template>
  <div>
    <div class="console-header-bar" :class="{ 'is-fixed': isFixed }" :data-theme="menuTheme">
      <div class="header-operate-left">
        <button
          type="button"
          class="console-header-menu-toggle"
          :aria-label="t(navOpen ? 'layout.header.closeMenu' : 'layout.header.openMenu')"
          :aria-expanded="navOpen"
          aria-controls="console-global-navigation"
          aria-haspopup="dialog"
          @pointermove="scheduleMenuHover"
          @pointerleave="leaveMenuTrigger"
          @click="toggleNavigation"
        >
          <span
            class="console-menu-glyph"
            :class="{ 'is-open': navOpen, 'is-animated': menuInteracted }"
            aria-hidden="true"
          >
            <span /><span /><span />
          </span>
        </button>
        <router-link
          class="header-logo-container"
          :aria-label="siteBranding.siteName || t('layout.navigation.home')"
          to="/client/dashboard"
          @click="emit('dismissNavigation')"
        >
          <template v-if="siteBranding.siteLogo">
            <img class="header-logo-image header-logo-image--full" :src="siteBranding.siteLogo" alt="" />
          </template>
          <template v-else>
            <img v-if="brandLogoSrc" class="header-logo-image" :src="brandLogoSrc" alt="" />
            <img
              v-else-if="siteBranding.siteName === '风尚云'"
              class="header-logo-image header-logo-image--full"
              :src="localBrandLogo"
              alt=""
            />
            <span v-else class="header-logo-mark" aria-hidden="true">{{ siteBranding.brandInitials }}</span>
            <span v-if="brandLogoSrc || siteBranding.siteName !== '风尚云'" class="header-logo-name">{{
              siteBranding.siteName
            }}</span>
          </template>
        </router-link>
        <router-link class="header-home-link" to="/client/dashboard" @click="emit('dismissNavigation')">
          <icon-home aria-hidden="true" /><span>{{ t('layout.navigation.home') }}</span>
        </router-link>
        <button
          type="button"
          class="header-favorites"
          :aria-expanded="navOpen && navView === 'favorites'"
          aria-controls="console-global-navigation"
          @click="openNavigation('favorites', true)"
        >
          {{ t('layout.navigation.favorites') }} <chevron-down-icon aria-hidden="true" />
        </button>
      </div>
      <a-menu
        v-if="layout !== 'side' && !isMobile && menu.length"
        mode="horizontal"
        :theme="menuTheme === 'dark' ? 'dark' : 'light'"
        :selected-keys="[active]"
        class="header-menu"
        ><menu-content :nav-data="menu"
      /></a-menu>
      <div class="operations-container">
        <header-search v-model="searchOpen" />
        <header-utilities
          v-model="utilityPanel"
          :formatted-balance="formattedBalance"
          :hover-blocked="navOpen || searchOpen || inboxVisible || settingStore.showSettingPanel || inboxDetailVisible"
        />
        <a-dropdown
          trigger="click"
          position="br"
          @popup-visible-change="(visible) => visible && emit('dismissNavigation')"
        >
          <a-button class="header-language" type="text" shape="square" :aria-label="t('layout.setting.language')">
            <template #icon><icon-translate /></template>
          </a-button>
          <template #content>
            <a-doption
              v-for="language in languageList"
              :key="language.value"
              class="console-header-popup-option"
              @click="handleLanguageSelect(language.value)"
            >
              {{ language.label }}
            </a-doption>
          </template>
        </a-dropdown>
        <a-trigger
          v-model:popup-visible="inboxVisible"
          trigger="click"
          position="br"
          content-class="console-header-popup"
          :popup-style="{ padding: 0 }"
          unmount-on-close
          @popup-visible-change="handleInboxVisible"
        >
          <a-badge :count="inboxUnread" :offset="[-2, 2]"
            ><a-button type="text" shape="square" :aria-label="$t('layout.header.inbox.title')"
              ><template #icon><notification-icon /></template></a-button
          ></a-badge>
          <template #content>
            <div class="inbox-panel">
              <div class="inbox-panel__head">
                <span class="inbox-panel__title">{{ t('layout.header.inbox.title') }}</span
                ><a-button v-if="inboxUnread > 0" type="text" size="small" @click="handleMarkAllReadClick">{{
                  t('layout.header.inbox.markAllRead')
                }}</a-button>
              </div>
              <a-spin :loading="feedLoading" :size="16">
                <div v-if="feedItems.length" class="inbox-panel__list">
                  <button
                    v-for="item in feedItems"
                    :key="item.id"
                    type="button"
                    class="inbox-item"
                    :class="{ 'inbox-item--unread': !item.read }"
                    @click="handleInboxItemClick(item)"
                  >
                    <span class="inbox-item__top"
                      ><a-tag size="small" :color="resolveTagColor(item.type)">{{ item.type_label }}</a-tag
                      ><span class="inbox-item__time">{{ formatInboxTime(item.created_at) }}</span></span
                    >
                    <span class="inbox-item__title">{{ item.title }}</span
                    ><span v-if="item.summary" class="inbox-item__summary">{{ item.summary }}</span>
                  </button>
                </div>
                <div v-else class="inbox-panel__empty">{{ t('layout.header.inbox.empty') }}</div>
              </a-spin>
              <button type="button" class="inbox-panel__foot" @click="handleNav('/client/notices')">
                {{ t('layout.notice.viewAll') }}
              </button>
            </div>
          </template>
        </a-trigger>
        <a-tooltip position="bottom" :content="t('layout.header.setting')"
          ><a-button
            type="text"
            shape="square"
            :aria-label="t('layout.header.setting')"
            data-setting-trigger
            @click="toggleSettingPanel"
            ><setting-icon /></a-button
        ></a-tooltip>
        <a-dropdown
          trigger="click"
          position="br"
          :popup-style="{ minWidth: '160px' }"
          @popup-visible-change="(visible) => visible && emit('dismissNavigation')"
        >
          <a-button class="header-user-btn" type="text" :aria-label="accountName">
            <span class="header-user-text"
              ><span class="header-user-account">{{ accountName }}</span
              ><span class="header-user-balance">{{ $t('layout.header.balance') }} {{ formattedBalance }}</span></span
            >
            <a-avatar class="header-user-avatar" :size="32"
              ><img
                v-if="userAvatarImage"
                :src="userAvatarImage"
                :alt="accountName"
                @error="userAvatarLoadFailed = true"
              /><template v-else>{{ userInitials }}</template></a-avatar
            >
          </a-button>
          <template #content>
            <a-doption
              class="operations-dropdown-container-item console-header-popup-option"
              @click="handleNav('/client/profile')"
              ><user-circle-icon />{{ t('layout.header.userMenu.profile') }}</a-doption
            >
            <a-doption
              class="operations-dropdown-container-item console-header-popup-option"
              @click="handleNav('/client/recharge')"
              ><wallet-icon />{{ t('client.dashboard.quickTopUp') }}</a-doption
            >
            <a-doption class="operations-dropdown-container-item console-header-popup-option" @click="handleLogout"
              ><poweroff-icon />{{ t('layout.header.signOut') }}</a-doption
            >
          </template>
        </a-dropdown>
      </div>
    </div>
    <a-modal
      v-model:visible="inboxDetailVisible"
      role="dialog"
      aria-modal="true"
      :aria-label="inboxDetailItem?.title || $t('layout.header.inboxDetail')"
      :title="inboxDetailItem?.title || $t('layout.header.inboxDetail')"
      :footer="Boolean(inboxDetailItem?.link)"
      :width="560"
    >
      <div class="inbox-detail">
        <div class="inbox-detail__meta">
          <a-tag size="small" :color="resolveTagColor(inboxDetailItem?.type || '')">{{
            inboxDetailItem?.type_label
          }}</a-tag
          ><span>{{ inboxDetailItem?.created_at }}</span>
        </div>
        <a-spin :loading="inboxDetailLoading" :size="16">
          <!-- 公告正文由共享白名单净化后的 Markdown 渲染结果提供。 -->
          <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
          <div v-if="inboxDetailHtml" class="inbox-detail__content" v-html="inboxDetailHtml"></div>
          <div v-else class="inbox-detail__content inbox-detail__content--text">
            {{ inboxDetailItem?.summary || $t('layout.header.noContent') }}
          </div>
        </a-spin>
      </div>
      <template v-if="inboxDetailItem?.link" #footer
        ><a-button type="primary" @click="handleInboxDetailLink">{{
          t('layout.header.inbox.viewDetail')
        }}</a-button></template
      >
    </a-modal>
  </div>
</template>
<script setup lang="ts">
import '@/style/console-menu-motion.css';

import { Message, Modal } from '@arco-design/web-vue';
import {
  IconDown as ChevronDownIcon,
  IconHome,
  IconNotification as NotificationIcon,
  IconPoweroff as PoweroffIcon,
  IconSafe as WalletIcon,
  IconSettings as SettingIcon,
  IconTranslate,
  IconUser as UserCircleIcon,
} from '@arco-design/web-vue/es/icon';
import { useEventListener } from '@vueuse/core';
import type { PropType } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { useSiteBrandingStore } from '@/app/stores/siteBranding';
import { useDeviceLayout } from '@/composables/useDeviceLayout';
import type { InboxItem } from '@/domains/content/useInbox';
import { useInbox } from '@/domains/content/useInbox';
import { useBalanceVisibility } from '@/domains/finance/useBalanceVisibility';
import { languageList, t } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { getActive } from '@/router';
import { useSettingStore, useUserStore } from '@/store';
import type { MenuRoute, ModeType } from '@/types/interface';
import { reportRequestError } from '@/utils/error';
import { toUserMessage } from '@/utils/userMessage';

import HeaderSearch from './HeaderSearch.vue';
import HeaderUtilities from './HeaderUtilities.vue';
import MenuContent from './MenuContent.vue';
import type { ConsoleNavigationView } from './menuRoutes';

const { theme, layout, menu, isFixed, navOpen, navView } = defineProps({
  theme: {
    type: String,
    default: 'light',
  },
  layout: {
    type: String,
    default: 'top',
  },
  menu: {
    type: Array as PropType<MenuRoute[]>,
    default: (): MenuRoute[] => [],
  },
  isFixed: {
    type: Boolean,
    default: false,
  },
  navOpen: Boolean,
  navView: { type: String as PropType<ConsoleNavigationView>, required: true },
});
const emit = defineEmits<{
  openNavigation: [view: ConsoleNavigationView, toggle: boolean];
  dismissNavigation: [];
}>();

const router = useRouter();
const settingStore = useSettingStore();
const user = useUserStore();
const siteBranding = useSiteBrandingStore();
const {
  unreadCount: inboxUnread,
  feedItems,
  feedLoading,
  fetchUnreadCount,
  fetchFeed,
  markRead,
  markAllRead,
} = useInbox();
const { isMobile } = useDeviceLayout();
const { changeLocale, locale, localeSwitching } = useLocale();

// 语言包按需加载：加载失败保持当前语言并提示，切换期间忽略其它切换请求。
async function handleLanguageSelect(value: string) {
  if (!value || value === locale.value) return;
  const applied = await changeLocale(value);
  if (!applied && !localeSwitching.value) {
    Message.warning(t('common.localeLoadFailed'));
  }
}

const active = computed(() => getActive());
const brandLogoSrc = computed(() => siteBranding.clientConsoleIcon);
const localBrandLogo = `${import.meta.env.BASE_URL}branding/logo@2x.png`;
const accountName = computed(() => user.userInfo.name || t('layout.header.accountFallback'));
const userInitials = computed(() => {
  const name = accountName.value.trim();
  return name.slice(0, 1) || siteBranding.brandInitials || t('layout.header.avatarFallback');
});
const userAvatarUrl = computed(() => String(user.userInfo.avatar || '').trim());
// 头像加载失败时显示首字母，避免保留破图。
const userAvatarLoadFailed = ref(false);
const userAvatarImage = computed(() => (userAvatarLoadFailed.value ? undefined : userAvatarUrl.value || undefined));
const { balanceHidden } = useBalanceVisibility();
const formattedBalance = computed(() => {
  if (balanceHidden.value) return '••••';
  const value = user.userInfo.cash_balance;
  const amount = Number(value);
  if (!Number.isFinite(amount)) {
    return '--';
  }
  return `¥${amount.toFixed(2)}`;
});

const menuTheme = computed(() => theme as ModeType);
const menuInteracted = ref(false);
const MENU_HOVER_DELAY_MS = 400;
let menuHoverTimer: number | undefined;
let menuHoverHandled = false;

function cancelMenuHover() {
  window.clearTimeout(menuHoverTimer);
  menuHoverTimer = undefined;
}

function leaveMenuTrigger() {
  cancelMenuHover();
  menuHoverHandled = false;
}

function navigationBlocked() {
  return (
    settingStore.showSettingPanel ||
    inboxDetailVisible.value ||
    Array.from(document.querySelectorAll('.arco-modal-wrapper, .arco-drawer-wrapper')).some(
      (panel) => panel.getClientRects().length,
    )
  );
}

function scheduleMenuHover(event: PointerEvent) {
  if (event.pointerType !== 'mouse' || menuHoverHandled) return;
  // 初次布局也会触发进入事件，只有实际移动到按钮上的鼠标才开始计时。
  menuHoverHandled = true;
  if (isMobile.value || navOpen || searchOpen.value) return;
  menuHoverTimer = window.setTimeout(() => {
    menuHoverTimer = undefined;
    if (!navOpen && !isMobile.value && !navigationBlocked()) openNavigation('all');
  }, MENU_HOVER_DELAY_MS);
}

function openNavigation(view: ConsoleNavigationView, toggle = false) {
  cancelMenuHover();
  activePanel.value = null;
  menuInteracted.value = true;
  inboxVisible.value = false;
  emit('openNavigation', view, toggle);
}

function toggleNavigation() {
  cancelMenuHover();
  if (navOpen) emit('dismissNavigation');
  else openNavigation('all', true);
}

function handleSearchShortcut(event: KeyboardEvent) {
  if (event.key === 'Escape') cancelMenuHover();
  if (
    event.defaultPrevented ||
    event.isComposing ||
    event.key !== '/' ||
    event.metaKey ||
    event.ctrlKey ||
    event.altKey ||
    navigationBlocked()
  ) {
    return;
  }
  const target = event.target;
  if (
    target instanceof Element &&
    target.closest('input, textarea, select, [contenteditable]:not([contenteditable="false"]), [role="dialog"]')
  ) {
    return;
  }
  event.preventDefault();
  searchOpen.value = true;
}

const handleNav = (url: string) => {
  emit('dismissNavigation');
  inboxVisible.value = false;
  router.push(url);
};

const toggleSettingPanel = () => {
  emit('dismissNavigation');
  settingStore.updateConfig({ showSettingPanel: true });
};

const inboxVisible = ref(false);
const activePanel = ref<'search' | 'support' | 'cost' | null>(null);
const searchOpen = computed({
  get: () => activePanel.value === 'search',
  set: (visible: boolean) => {
    if (visible || searchOpen.value) activePanel.value = visible ? 'search' : null;
  },
});
const utilityPanel = computed({
  get: () => (activePanel.value === 'search' ? null : activePanel.value),
  set: (key: 'support' | 'cost' | null) => {
    if (key || !searchOpen.value) activePanel.value = key;
  },
});

// 顶栏浮层与全局导航互斥，避免悬停计时结束后抢走搜索焦点。
watch(activePanel, (panel) => {
  if (!panel) return;
  cancelMenuHover();
  inboxVisible.value = false;
  emit('dismissNavigation');
});

const handleInboxVisible = (visible: boolean) => {
  if (visible) {
    activePanel.value = null;
    emit('dismissNavigation');
    fetchFeed(10);
  }
};

const handleInboxItemClick = (item: InboxItem) => {
  markRead(item);
  inboxVisible.value = false;
  openInboxDetail(item);
};

const inboxDetailVisible = ref(false);
const inboxDetailItem = ref<InboxItem | null>(null);
const inboxDetailLoading = ref(false);
const inboxDetailHtml = ref('');

// 点击消息统一弹窗展示全文：个性化消息全文在 summary（纯文本）；
// 公告只有摘要，需另调详情接口取 markdown 全文渲染。
const openInboxDetail = async (item: InboxItem) => {
  inboxDetailItem.value = item;
  inboxDetailHtml.value = '';
  inboxDetailVisible.value = true;
  if (item.source !== 'notice') return;
  inboxDetailLoading.value = true;
  try {
    const noticeId = item.id.replace('notice-', '');
    // markdown-it 体积较大且只有公告全文渲染在用：与详情接口并行异步加载，
    // 模块就绪前弹窗保持 loading（v-else 有摘要文本占位），不会闪空。
    const [response, { renderMarkdown }] = await Promise.all([
      clientApi.noticeDetail(noticeId),
      import('@/utils/markdown'),
    ]);
    const content = (response.data as { content?: string } | undefined)?.content || '';
    inboxDetailHtml.value = renderMarkdown(content, {
      imageAltFallback: item.title || t('layout.header.inboxImageAlt'),
    });
  } catch {
    // 加载失败（详情接口或 markdown 模块）时退回列表摘要展示，并给出提示
    Message.error(t('layout.notice.detailLoadFailed'));
  } finally {
    inboxDetailLoading.value = false;
  }
};

const handleInboxDetailLink = () => {
  inboxDetailVisible.value = false;
  const link = inboxDetailItem.value?.link;
  if (link) router.push(link);
};

const handleMarkAllRead = () => {
  Modal.confirm({
    title: t('layout.header.markAllReadTitle'),
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('layout.header.markAllReadTitle') },
    content: t('layout.header.markAllReadBody'),
    okText: t('common.confirm'),
    cancelText: t('common.cancel'),
    maskClosable: false,
    onBeforeOk: async () => {
      try {
        await markAllRead();
        Message.success(t('layout.notice.markAllRead'));
        return true;
      } catch (error: unknown) {
        reportRequestError(error, t('common.errors.requestFailed'));
        return false;
      }
    },
  });
};

const handleMarkAllReadClick = () => handleMarkAllRead();

const resolveTagColor = (type: string): string => {
  if (type === 'invoice_overdue_reminder' || type === 'service_expire_reminder') return 'red';
  if (type === 'invoice_payment_reminder' || type === 'service_renew_reminder' || type === 'ticket_pending_reminder')
    return 'orange';
  if (type === 'order_paid' || type === 'ticket_staff_reply') return 'green';
  if (type === 'notice') return 'arcoblue';
  return 'gray';
};

const formatInboxTime = (value: string | null): string => {
  if (!value) return '';
  const date = new Date(value.replace(/-/g, '/'));
  if (Number.isNaN(date.getTime())) return value;
  const diff = Date.now() - date.getTime();
  const minute = 60 * 1000;
  const hour = 60 * minute;
  const day = 24 * hour;
  if (diff < minute) return t('layout.header.justNow');
  if (diff < hour) return t('layout.header.minutesAgo', { count: Math.floor(diff / minute) });
  if (diff < day) return t('layout.header.hoursAgo', { count: Math.floor(diff / hour) });
  if (diff < 7 * day) return t('layout.header.daysAgo', { count: Math.floor(diff / day) });
  return `${date.getMonth() + 1}-${date.getDate()}`;
};

const handleLogout = () => {
  const redirect = router.currentRoute.value.fullPath;
  Modal.confirm({
    title: t('layout.header.signOut'),
    ...{ role: 'dialog', 'aria-modal': true, 'aria-label': t('layout.header.signOut') },
    content: t('layout.header.logoutBody'),
    okText: t('layout.header.confirmSignOut'),
    cancelText: t('common.cancel'),
    maskClosable: false,
    onBeforeOk: async () => {
      try {
        await user.logout();
        await router.push({ path: '/client/login', query: { redirect: encodeURIComponent(redirect) } });
        return true;
      } catch (error: unknown) {
        Message.error(toUserMessage((error as { message?: string })?.message, t('common.errors.requestFailed')));
        return false;
      }
    },
  });
};

onMounted(() => {
  siteBranding.fetchSiteConfig();
  fetchUnreadCount();
});

useEventListener('keydown', handleSearchShortcut);
onBeforeUnmount(cancelMenuHover);
</script>
<style lang="less" scoped>
.console-header-bar {
  position: relative;
  z-index: 1000;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  height: var(--fs-header-height);
  width: 100%;
  padding-inline-end: 12px;
  color: var(--fs-nav-ink);
  background: var(--fs-nav-surface);
  border-bottom: 1px solid var(--fs-nav-header-rule);
  font: 400 12px / 20px var(--fs-nav-font);

  &.is-fixed {
    position: fixed;
    inset: 0 0 auto;
  }
}
.header-user-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.inbox-item,
.inbox-panel__foot {
  display: block;
  width: 100%;
  text-align: left;
  font: inherit;
  background: transparent;
  border: 0;
  cursor: pointer;
}
.inbox-item__title,
.inbox-item__summary {
  display: block;
}

.header-menu {
  flex: 1 1 auto;
  display: inline-flex;
  min-width: 0;

  font-family: inherit;

  :deep(.arco-menu-item),
  :deep(.arco-menu-pop-header) {
    min-width: unset;
    font-size: 12px;
  }

  &.arco-menu-light :deep(.arco-menu-item),
  &.arco-menu-light :deep(.arco-menu-pop-header) {
    --color-text-2: var(--fs-nav-secondary);
    --color-text-3: var(--fs-nav-secondary);
    --color-fill-2: var(--fs-nav-hover);
  }
}

.operations-container {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  flex: 1 1 auto;
  min-width: 0;
  margin-left: auto;

  .arco-trigger {
    display: flex;
    align-items: center;
    justify-content: center;
  }

  :deep(.arco-btn-shape-square:not(.header-user-btn)) {
    width: 46px;
    height: calc(var(--fs-header-height) - 1px);
    padding: 0;
    color: var(--fs-nav-secondary);
    font-size: 16px;

    &:hover,
    &:focus-visible {
      color: var(--fs-nav-ink);
      background: var(--fs-nav-hover);
    }
  }

  :deep(.arco-badge-number) {
    background-color: var(--fs-nav-accent);
  }
}

.header-operate-left {
  display: flex;
  align-items: center;
  min-width: 0;
  align-self: stretch;
}

.console-header-menu-toggle,
.header-favorites {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  background: transparent;
  color: inherit;
  border: 0;
  cursor: pointer;
  font: inherit;
}

.console-header-menu-toggle {
  justify-content: center;
  align-self: stretch;
  flex: 0 0 48px;
  padding: 0;
  transition:
    color 500ms ease-out,
    background-color 500ms ease-out;

  &:hover {
    background: var(--fs-nav-hover);
  }
  &[aria-expanded='true'] {
    color: var(--fs-nav-on-accent);
    background: var(--fs-nav-accent);
  }
}

.header-home-link,
.header-favorites,
.header-logo-container {
  min-width: 0;
  align-self: stretch;
  display: inline-flex;
  align-items: center;
  gap: 8px;
  padding: 0 12px;
  border: 0;
  background: transparent;
  color: var(--fs-nav-ink);
  text-decoration: none;
  transition:
    color 300ms ease-in,
    background-color 300ms ease-in;

  &:hover,
  &[aria-expanded='true'] {
    background: var(--fs-nav-hover);
    color: var(--fs-nav-ink);
  }
}

.header-logo-container {
  font: inherit;
  font-size: 16px;
  font-weight: 600;
}

.header-home-link {
  white-space: nowrap;
  svg {
    font-size: 16px;
  }
}

.header-favorites {
  position: relative;
  white-space: nowrap;
  color: var(--fs-nav-secondary);

  &::before {
    content: '';
    position: absolute;
    inset-inline-start: 0;
    height: 16px;
    border-inline-start: 1px solid var(--fs-nav-rule);
  }
}

.header-logo-image,
.header-logo-mark {
  flex: 0 0 auto;
  width: 28px;
  height: 28px;
  object-fit: contain;
}

.header-logo-image--full {
  width: 84px;
  height: 34px;
}

.header-logo-mark {
  display: inline-grid;
  place-items: center;
  color: var(--fs-nav-on-accent);
  background: var(--fs-nav-accent);
  font-size: 12px;
}

.header-logo-name {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.console-header-bar a:focus-visible,
.console-header-bar button:focus-visible {
  outline: 2px solid var(--fs-nav-accent);
  outline-offset: -2px;
}

.header-user-text {
  display: grid;
  justify-items: end;
  min-width: 0;
  font-size: 12px;
  line-height: 16px;
  letter-spacing: 0;
}

.header-user-account {
  display: block;
  color: var(--fs-nav-ink);
  max-width: 10em;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.operations-container .header-user-btn {
  width: auto;
  height: calc(var(--fs-header-height) - 1px);
  padding: 0 0 0 12px;
  font-size: 12px;

  :deep(.arco-btn-content) {
    display: inline-flex;
    align-items: center;
    gap: 8px;
  }
}

// 账号头像使用独立尺寸，避免头部高度变化。
.header-user-btn .header-user-avatar {
  background: var(--fs-nav-avatar);
  color: var(--fs-nav-on-accent);
  font-family: var(--fs-nav-font);
  width: 32px;
  height: 32px;
  flex-shrink: 0;
}

.header-user-balance {
  color: var(--fs-nav-secondary);
  line-height: 16px;
}

@media (width < 768px) {
  .console-header-bar {
    padding-inline-end: 4px;
    gap: 0;
  }
  .header-home-link,
  .header-favorites,
  .header-user-text {
    display: none;
  }

  .header-logo-container {
    padding-inline: 4px;
  }

  .operations-container :deep(.arco-btn-shape-square:not(.header-user-btn)) {
    width: 44px;
  }

  .header-user-btn {
    min-width: 44px;
    padding-inline: 6px;
  }
}

@media (width < 360px) {
  .header-logo-container .header-logo-mark {
    display: none;
  }
  .header-logo-image--full {
    width: 64px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .console-header-menu-toggle,
  .header-home-link,
  .header-favorites,
  .header-logo-container {
    transition: none;
  }
}

.operations-dropdown-container-item {
  width: 100%;
  display: flex;
  align-items: center;

  :deep(.arco-dropdown-option-content) {
    display: flex;
    align-items: center;
  }

  .arco-icon {
    font-size: 8px;
    margin-right: 8px;
  }

  :deep(.arco-dropdown-option) {
    width: 100%;
    margin-bottom: 0;
  }

  &:last-child {
    :deep(.arco-dropdown-option) {
      margin-bottom: 8px;
    }
  }
}

.inbox-panel {
  width: 340px;
  max-width: 88vw;
  color: var(--fs-nav-ink);
  background: var(--fs-nav-surface);

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 16px;
    border-bottom: 1px solid var(--fs-nav-rule);
  }

  &__title {
    font-size: 16px;
    line-height: 24px;
    color: var(--fs-nav-ink);
  }

  &__list {
    max-height: 380px;
    overflow-y: auto;
  }

  &__empty {
    padding: 40px 16px;
    text-align: center;
    color: var(--fs-nav-placeholder);
    font-size: 12px;
    line-height: 20px;
  }

  &__foot {
    padding: 10px 16px;
    text-align: center;
    color: var(--fs-nav-accent);
    font-size: 12px;
    line-height: 20px;
    border-top: 1px solid var(--fs-nav-rule);
    cursor: pointer;

    &:hover {
      background: var(--fs-nav-hover);
    }
  }
}

.inbox-detail {
  &__meta {
    display: flex;
    align-items: center;
    gap: 8px;
    margin-bottom: 16px;
    color: var(--color-text-3);
    font-size: 12px;
    line-height: 20px;
  }

  &__content {
    max-height: 55vh;
    min-height: 48px;
    overflow-y: auto;
    color: var(--color-text-1);
    font-size: 14px;
    line-height: 22px;
    line-height: 24px;
    overflow-wrap: break-word;

    :deep(h1),
    :deep(h2),
    :deep(h3),
    :deep(h4) {
      margin: 24px 0 8px;
      font-weight: 600;
    }

    :deep(p),
    :deep(ul),
    :deep(ol),
    :deep(pre),
    :deep(blockquote),
    :deep(table) {
      margin: 0 0 16px;
    }

    :deep(a) {
      color: rgb(var(--primary-6));
    }

    :deep(img) {
      max-width: 100%;
      height: auto;
    }

    :deep(pre) {
      padding: 16px 16px;
      overflow-x: auto;
      background: var(--color-fill-2);
    }

    :deep(blockquote) {
      padding: 8px 16px;
      border-left: 8px solid rgb(var(--primary-6));
      background: var(--color-fill-2);
    }

    /* 与内容详情的 .reader-content 同口径：reset 清掉了列表符号，公告正文要按语义补回 */
    :deep(ul),
    :deep(ol) {
      padding-left: 1.7em;
    }

    :deep(ul) {
      list-style: disc;
    }

    :deep(ol) {
      list-style: decimal;
    }

    :deep(li) {
      margin-bottom: 4px;
      list-style: inherit;
    }

    :deep(li > p) {
      margin-bottom: 4px;
    }

    :deep(li > p:last-child) {
      margin-bottom: 0;
    }

    &--text {
      white-space: pre-line;
    }
  }
}

.inbox-item {
  padding: 12px 16px;
  border-bottom: 1px solid var(--fs-nav-rule);
  cursor: pointer;
  transition: background 0.2s;

  &:hover {
    background: var(--fs-nav-hover);
  }

  &:last-child {
    border-bottom: none;
  }

  &--unread {
    position: relative;

    .inbox-item__title {
      font-weight: 600;
    }

    &::before {
      content: '';
      position: absolute;
      left: 6px;
      top: 18px;
      width: 6px;
      height: 6px;
      border-radius: 50%;
      background: rgb(var(--red-6));
    }
  }

  &__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
  }

  &__time {
    color: var(--fs-nav-placeholder);
    font-size: 12px;
    line-height: 20px;
  }

  &__title {
    color: var(--fs-nav-ink);
    font-size: 14px;
    line-height: 22px;
    margin-bottom: 4px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__summary {
    color: var(--fs-nav-secondary);
    font-size: 12px;
    line-height: 20px;
    display: -webkit-box;
    -webkit-line-clamp: 2;
    line-clamp: 2;
    -webkit-box-orient: vertical;
    overflow: hidden;
  }
}
</style>
<!-- eslint-disable-next-line vue-scoped-css/enforce-style-type -->
<style lang="less">
.operations-dropdown-container-item {
  .arco-dropdown-option-content {
    display: flex;
    align-items: center;
  }
}
</style>
