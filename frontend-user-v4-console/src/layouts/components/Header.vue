<template>
  <div :class="layoutCls">
    <t-head-menu :class="menuCls" :theme="menuTheme" expand-type="popup" :value="active">
      <template #logo>
        <span v-if="showLogo" class="header-logo-container" @click="handleNav('/client/dashboard')">
          <template v-if="siteBranding.brandingResolved">
            <span class="header-logo-mark">{{ siteBranding.brandInitials }}</span>
            <span class="header-logo-name">{{ siteBranding.siteName }}</span>
          </template>
        </span>
        <div v-else class="header-operate-left">
          <t-button theme="default" shape="square" variant="text" :title="sidebarButtonTitle" @click="changeCollapsed">
            <view-list-icon class="collapsed-icon" />
          </t-button>
          <t-breadcrumb class="header-breadcrumb">
            <t-breadcrumbItem v-for="item in breadcrumbs" :key="item.key" :to="item.to">
              {{ item.title }}
            </t-breadcrumbItem>
          </t-breadcrumb>
        </div>
      </template>
      <template v-if="layout !== 'side'" #default>
        <menu-content class="header-menu" :nav-data="menu" />
      </template>
      <template #operations>
        <div class="operations-container">
          <t-popup
            v-model:visible="inboxVisible"
            trigger="click"
            placement="bottom-right"
            :overlay-inner-style="{ padding: 0 }"
            destroy-on-close
            @visible-change="handleInboxVisible"
          >
            <template #content>
              <div class="inbox-panel">
                <div class="inbox-panel__head">
                  <span class="inbox-panel__title">{{ t('layout.header.inbox.title') }}</span>
                  <t-button
                    v-if="inboxUnread > 0"
                    theme="primary"
                    variant="text"
                    size="small"
                    @click="handleMarkAllReadClick"
                  >
                    {{ t('layout.header.inbox.markAllRead') }}
                  </t-button>
                </div>
                <t-loading :loading="feedLoading" size="small">
                  <div v-if="feedItems.length" class="inbox-panel__list">
                    <div
                      v-for="item in feedItems"
                      :key="item.id"
                      class="inbox-item"
                      :class="{ 'inbox-item--unread': !item.read }"
                      @click="handleInboxItemClick(item)"
                    >
                      <div class="inbox-item__top">
                        <t-tag size="small" variant="light" :theme="resolveTagTheme(item.type)">{{
                          item.type_label
                        }}</t-tag>
                        <span class="inbox-item__time">{{ formatInboxTime(item.created_at) }}</span>
                      </div>
                      <div class="inbox-item__title">{{ item.title }}</div>
                      <div v-if="item.summary" class="inbox-item__summary">{{ item.summary }}</div>
                    </div>
                  </div>
                  <div v-else class="inbox-panel__empty">{{ t('layout.header.inbox.empty') }}</div>
                </t-loading>
                <div class="inbox-panel__foot" @click="handleNav('/client/notices')">
                  {{ t('layout.notice.viewAll') }}
                </div>
              </div>
            </template>
            <t-badge :count="inboxUnread" :offset="[-2, 2]" size="small">
              <t-button theme="default" shape="square" variant="text" :title="$t('layout.header.inbox.title')">
                <template #icon><notification-icon /></template>
              </t-button>
            </t-badge>
          </t-popup>
          <t-dropdown :min-column-width="140" trigger="click" @click="handleLanguageCommand">
            <template #dropdown>
              <t-dropdown-item
                v-for="item in languageList"
                :key="`lang-${item.value}`"
                :value="String(item.value)"
                class="operations-dropdown-container-item"
              >
                <check-icon v-if="locale === item.value" />
                {{ item.content }}
              </t-dropdown-item>
            </template>
            <t-button theme="default" shape="square" variant="text" :aria-label="t('layout.header.language')">
              <template #icon><translate-icon /></template>
            </t-button>
          </t-dropdown>
          <t-tooltip placement="bottom" :content="t('layout.header.setting')">
            <t-button
              theme="default"
              shape="square"
              variant="text"
              :aria-label="t('layout.header.setting')"
              data-setting-trigger
              @click="toggleSettingPanel"
            >
              <setting-icon />
            </t-button>
          </t-tooltip>
          <t-dropdown :min-column-width="160" trigger="click">
            <template #dropdown>
              <t-dropdown-item class="operations-dropdown-container-item" @click="handleNav('/client/profile')">
                <user-circle-icon />{{ t('layout.header.userMenu.profile') }}
              </t-dropdown-item>
              <t-dropdown-item class="operations-dropdown-container-item" @click="handleNav('/client/recharge')">
                <wallet-icon />{{ t('client.dashboard.quickTopUp') }}
              </t-dropdown-item>
              <t-dropdown-item class="operations-dropdown-container-item" @click="handleLogout">
                <poweroff-icon />{{ t('layout.header.signOut') }}
              </t-dropdown-item>
            </template>
            <t-button class="header-user-btn" theme="default" variant="text">
              <template #icon>
                <t-avatar
                  class="header-user-avatar"
                  size="small"
                  :image="userAvatarImage"
                  @error="userAvatarLoadFailed = true"
                  >{{ userInitials }}</t-avatar
                >
              </template>
              <span class="header-user-account">{{ accountName }}</span>
              <span class="header-user-balance">{{ $t('layout.header.balance') }} {{ formattedBalance }}</span>
              <template #suffix><chevron-down-icon /></template>
            </t-button>
          </t-dropdown>
        </div>
      </template>
    </t-head-menu>
    <t-dialog
      v-model:visible="inboxDetailVisible"
      :header="inboxDetailItem?.title || $t('layout.header.inboxDetail')"
      :footer="inboxDetailItem?.link ? undefined : false"
      width="560px"
    >
      <div class="inbox-detail">
        <div class="inbox-detail__meta">
          <t-tag size="small" variant="light" :theme="resolveTagTheme(inboxDetailItem?.type || '')">{{
            inboxDetailItem?.type_label
          }}</t-tag>
          <span>{{ inboxDetailItem?.created_at }}</span>
        </div>
        <t-loading :loading="inboxDetailLoading" size="small">
          <!-- inboxDetailHtml 由 renderMarkdown() 产出（shared 白名单净化），公告正文专用 -->
          <!-- eslint-disable-next-line vue/no-v-html -- 内容已过 sanitizeRenderedHtml 白名单净化 -->
          <div v-if="inboxDetailHtml" class="inbox-detail__content" v-html="inboxDetailHtml"></div>
          <div v-else class="inbox-detail__content inbox-detail__content--text">
            {{ inboxDetailItem?.summary || $t('layout.header.noContent') }}
          </div>
        </t-loading>
      </div>
      <template v-if="inboxDetailItem?.link" #footer>
        <t-button theme="primary" @click="handleInboxDetailLink">{{ t('layout.header.inbox.viewDetail') }}</t-button>
      </template>
    </t-dialog>
  </div>
</template>
<script setup lang="ts">
import {
  CheckIcon,
  ChevronDownIcon,
  NotificationIcon,
  PoweroffIcon,
  SettingIcon,
  TranslateIcon,
  UserCircleIcon,
  ViewListIcon,
  WalletIcon,
} from 'tdesign-icons-vue-next';
import { DialogPlugin, MessagePlugin } from 'tdesign-vue-next';
import type { PropType } from 'vue';
import { computed, onMounted, ref } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useRoute, useRouter } from 'vue-router';

import clientApi from '@/api/client';
import { useSiteBrandingStore } from '@/app/stores/siteBranding';
import { useDeviceLayout } from '@/composables/useDeviceLayout';
import { prefix } from '@/config/global';
import type { InboxItem } from '@/domains/content/useInbox';
import { useInbox } from '@/domains/content/useInbox';
import type { LocalizedTitle } from '@/locales';
import { languageList, t } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { getActive } from '@/router';
import { useSettingStore, useUserStore } from '@/store';
import type { MenuRoute, ModeType } from '@/types/interface';

import MenuContent from './MenuContent.vue';

const { theme, layout, showLogo, menu, isFixed, isCompact } = defineProps({
  theme: {
    type: String,
    default: 'light',
  },
  layout: {
    type: String,
    default: 'top',
  },
  showLogo: {
    type: Boolean,
    default: true,
  },
  menu: {
    type: Array as PropType<MenuRoute[]>,
    default: (): MenuRoute[] => [],
  },
  isFixed: {
    type: Boolean,
    default: false,
  },
  isCompact: {
    type: Boolean,
    default: false,
  },
  maxLevel: {
    type: Number,
    default: 3,
  },
});

const router = useRouter();
const route = useRoute();
const { locale } = useLocale();
const settingStore = useSettingStore();

// 语言切换入口从设置抽屉提到头部：与管理端同款交互
const { changeLocale, localeSwitching } = useLocale();

// 语言包按需加载：加载失败保持当前语言并提示，切换期间忽略其它切换请求。
async function handleLanguageCommand(dropdownItem: string | number | { [key: string]: unknown }) {
  // t-dropdown 的 click 回调给的是选项对象本身（{ value, content, ... }），
  // 不是裸值。直接 String(对象) 会得到 '[object Object]'，changeLocale 拿它
  // 不匹配任何 locale，于是顶栏语言切换看起来「点了没反应」；
  // 设置抽屉里是 radio 直接传字符串，所以那边正常。
  const rawValue = dropdownItem && typeof dropdownItem === 'object' ? dropdownItem.value : dropdownItem;
  const next = String(rawValue ?? '');
  if (!next || next === locale.value) return;
  const applied = await changeLocale(next);
  if (!applied && !localeSwitching.value) {
    MessagePlugin.warning(t('common.localeLoadFailed'));
  }
}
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

const active = computed(() => getActive());
const breadcrumbs = computed(() => {
  return route.matched.reduce<Array<{ key: string; to: RouteLocationRaw; title: string }>>(
    (breadcrumbArray, matchedRoute) => {
      const { meta, path } = matchedRoute;
      if (path === '/client' || meta?.hiddenBreadcrumb) {
        return breadcrumbArray;
      }

      const title = meta?.title as LocalizedTitle | undefined;
      const renderedTitle = title?.[locale.value as keyof LocalizedTitle] || title?.zh_CN || '';
      if (renderedTitle) {
        const to: RouteLocationRaw = matchedRoute.name ? { name: matchedRoute.name, params: route.params } : path;
        breadcrumbArray.push({ key: matchedRoute.name?.toString() || path, to, title: renderedTitle });
      }
      return breadcrumbArray;
    },
    [],
  );
});
const accountName = computed(() => user.userInfo.name || t('layout.header.accountFallback'));
const userInitials = computed(() => {
  const name = accountName.value.trim();
  return name.slice(0, 1) || siteBranding.brandInitials || t('layout.header.avatarFallback');
});
const userAvatarUrl = computed(() => String(user.userInfo.avatar || '').trim());
// 头像加载失败时清空地址，让 t-avatar 回退显示首字母内容，而不是一直转圈/破图
const userAvatarLoadFailed = ref(false);
const userAvatarImage = computed(() => (userAvatarLoadFailed.value ? undefined : userAvatarUrl.value || undefined));
const formattedBalance = computed(() => {
  const value = user.userInfo.cash_balance;
  const amount = Number(value);
  if (!Number.isFinite(amount)) {
    return '--';
  }
  return `¥${amount.toFixed(2)}`;
});

const layoutCls = computed(() => [`${prefix}-header-layout`]);

const menuCls = computed(() => {
  return [
    {
      [`${prefix}-header-menu`]: !isFixed,
      [`${prefix}-header-menu-fixed`]: isFixed,
      [`${prefix}-header-menu-fixed-side`]: layout === 'side' && isFixed,
      [`${prefix}-header-menu-fixed-side-compact`]: layout === 'side' && isFixed && isCompact,
    },
  ];
});
const menuTheme = computed(() => theme as ModeType);
const sidebarButtonTitle = computed(() =>
  settingStore.isMobileSidebarVisible ? t('layout.header.closeMenu') : t('layout.header.openMenu'),
);

const changeCollapsed = () => {
  if (isMobile.value) {
    settingStore.updateConfig({
      isMobileSidebarVisible: !settingStore.isMobileSidebarVisible,
    });
    return;
  }

  settingStore.updateConfig({
    isSidebarCompact: !settingStore.isSidebarCompact,
  });
};

const handleNav = (url: string) => {
  inboxVisible.value = false;
  router.push(url);
};

const toggleSettingPanel = () => {
  settingStore.updateConfig({ showSettingPanel: true });
};

const inboxVisible = ref(false);

const handleInboxVisible = (visible: boolean) => {
  if (visible) {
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
    MessagePlugin.error(t('layout.notice.detailLoadFailed'));
  } finally {
    inboxDetailLoading.value = false;
  }
};

const handleInboxDetailLink = () => {
  inboxDetailVisible.value = false;
  const link = inboxDetailItem.value?.link;
  if (link) router.push(link);
};

const handleMarkAllRead = async () => {
  const confirmed = await new Promise<boolean>((resolve) => {
    const dialog = DialogPlugin.confirm({
      header: t('layout.header.markAllReadTitle'),
      body: t('layout.header.markAllReadBody'),
      confirmBtn: t('common.confirm'),
      onConfirm: () => {
        dialog.destroy();
        resolve(true);
      },
      onCancel: () => {
        dialog.destroy();
        resolve(false);
      },
      onClose: () => {
        dialog.destroy();
        resolve(false);
      },
    });
  });
  if (!confirmed) return;
  markAllRead();
  MessagePlugin.success(t('layout.notice.markAllRead'));
};

const handleMarkAllReadClick = () => {
  handleMarkAllRead();
};

const resolveTagTheme = (type: string): 'primary' | 'warning' | 'danger' | 'success' | 'default' => {
  if (type === 'invoice_overdue_reminder' || type === 'service_expire_reminder') return 'danger';
  if (type === 'invoice_payment_reminder' || type === 'service_renew_reminder' || type === 'ticket_pending_reminder')
    return 'warning';
  if (type === 'order_paid' || type === 'ticket_staff_reply') return 'success';
  if (type === 'notice') return 'primary';
  return 'default';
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

const handleLogout = async () => {
  const confirmed = await new Promise<boolean>((resolve) => {
    const dialog = DialogPlugin.confirm({
      header: t('layout.header.signOut'),
      body: t('layout.header.logoutBody'),
      confirmBtn: t('layout.header.confirmSignOut'),
      onConfirm: () => {
        dialog.destroy();
        resolve(true);
      },
      onCancel: () => {
        dialog.destroy();
        resolve(false);
      },
      onClose: () => {
        dialog.destroy();
        resolve(false);
      },
    });
  });
  if (!confirmed) return;
  const redirect = router.currentRoute.value.fullPath;
  await user.logout();
  await router.push({
    path: '/client/login',
    query: { redirect: encodeURIComponent(redirect) },
  });
};

onMounted(() => {
  siteBranding.fetchSiteConfig();
  fetchUnreadCount();
});
</script>
<style lang="less" scoped>
.@{starter-prefix}-header {
  &-menu-fixed {
    position: fixed;
    top: 0;
    z-index: 1001;

    :deep(.t-head-menu__inner) {
      padding-right: var(--td-comp-margin-xl);
    }

    &-side {
      left: 232px;
      right: 0;
      z-index: 10;
      width: auto;
      transition: all 0.3s;

      &-compact {
        left: 64px;
      }
    }
  }

  &-logo-container {
    cursor: pointer;
    display: inline-flex;
  }
}

.header-menu {
  flex: 1 1 auto;
  display: inline-flex;

  :deep(.t-menu__item) {
    min-width: unset;
  }
}

.operations-container {
  display: flex;
  align-items: center;

  .t-popup__reference {
    display: flex;
    align-items: center;
    justify-content: center;
  }

  gap: var(--td-comp-margin-s);
}

.header-operate-left {
  display: flex;
  align-items: center;
  line-height: 0;
  gap: var(--td-comp-margin-m);
}

.header-breadcrumb {
  margin: 0;

  :deep(.t-breadcrumb__item) {
    max-width: 150px;
  }
}

.header-logo-container {
  min-width: 184px;
  height: var(--td-comp-size-l);
  display: flex;
  align-items: center;
  gap: var(--td-comp-margin-s);
  margin-left: var(--td-comp-margin-xl);
  color: var(--td-text-color-primary);
  font: var(--td-font-title-medium);

  &:hover {
    cursor: pointer;
  }
}

.header-logo-mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: var(--td-comp-size-l);
  height: var(--td-comp-size-l);
  border-radius: var(--td-radius-medium);
  color: var(--td-text-color-anti);
  background: var(--td-brand-color);
  font: var(--td-font-body-medium);
}

.header-logo-name {
  white-space: nowrap;
}

.header-user-account {
  display: inline-flex;
  align-items: center;
  color: var(--td-text-color-primary);
  max-width: 10em;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.header-user-btn {
  :deep(.t-button__text) {
    display: inline-flex;
    align-items: center;
    gap: var(--td-comp-margin-s);
    /* TDesign 只对 svg 图标补 margin-left，头像不是 svg，这里手动补上与账号名的间距 */
    margin-left: 10px;
  }
}

// size="small" 对应 24px（.t-avatar.t-size-s），这里用更高优先级的选择器覆盖到 28px
.header-user-btn .header-user-avatar {
  background: var(--td-brand-color-light);
  color: var(--td-brand-color);
  width: 28px;
  height: 28px;
  flex-shrink: 0;
}

.header-user-balance {
  color: var(--td-text-color-secondary);
  font: var(--td-font-body-small);
}

:deep(.t-head-menu__inner) {
  border-bottom: 1px solid var(--td-component-stroke);
}

.t-menu--light {
  .header-user-account {
    color: var(--td-text-color-primary);
  }
}

.t-menu--dark {
  .t-head-menu__inner {
    border-bottom: 1px solid var(--td-gray-color-10);
  }

  .header-user-account {
    color: rgb(255 255 255 / 55%);
  }
}

@media (max-width: @screen-sm-max) {
  .header-breadcrumb,
  .header-user-balance {
    display: none;
  }

  .header-user-account {
    max-width: 6em;
  }
}

.operations-dropdown-container-item {
  width: 100%;
  display: flex;
  align-items: center;

  :deep(.t-dropdown__item-text) {
    display: flex;
    align-items: center;
  }

  .t-icon {
    font-size: var(--td-comp-size-xxxs);
    margin-right: var(--td-comp-margin-s);
  }

  :deep(.t-dropdown__item) {
    width: 100%;
    margin-bottom: 0;
  }

  &:last-child {
    :deep(.t-dropdown__item) {
      margin-bottom: 8px;
    }
  }
}

.inbox-panel {
  width: 340px;
  max-width: 88vw;

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 16px;
    border-bottom: 1px solid var(--td-component-stroke);
  }

  &__title {
    font: var(--td-font-title-small);
    color: var(--td-text-color-primary);
  }

  &__list {
    max-height: 380px;
    overflow-y: auto;
  }

  &__empty {
    padding: 40px 16px;
    text-align: center;
    color: var(--td-text-color-placeholder);
    font: var(--td-font-body-small);
  }

  &__foot {
    padding: 10px 16px;
    text-align: center;
    color: var(--td-brand-color);
    font: var(--td-font-body-small);
    border-top: 1px solid var(--td-component-stroke);
    cursor: pointer;

    &:hover {
      background: var(--td-bg-color-container-hover);
    }
  }
}

.inbox-detail {
  &__meta {
    display: flex;
    align-items: center;
    gap: var(--td-comp-margin-s);
    margin-bottom: var(--td-comp-margin-m);
    color: var(--td-text-color-placeholder);
    font: var(--td-font-body-small);
  }

  &__content {
    max-height: 55vh;
    min-height: 48px;
    overflow-y: auto;
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    line-height: var(--td-line-height-body-large);
    overflow-wrap: break-word;

    :deep(h1),
    :deep(h2),
    :deep(h3),
    :deep(h4) {
      margin: var(--td-comp-margin-l) 0 var(--td-comp-margin-s);
      font-weight: 600;
    }

    :deep(p),
    :deep(ul),
    :deep(ol),
    :deep(pre),
    :deep(blockquote),
    :deep(table) {
      margin: 0 0 var(--td-comp-margin-m);
    }

    :deep(a) {
      color: var(--td-brand-color);
    }

    :deep(img) {
      max-width: 100%;
      height: auto;
    }

    :deep(pre) {
      padding: var(--td-comp-paddingTB-m) var(--td-comp-paddingLR-m);
      overflow-x: auto;
      background: var(--td-bg-color-component);
    }

    :deep(blockquote) {
      padding: var(--td-comp-paddingTB-s) var(--td-comp-paddingLR-m);
      border-left: var(--td-comp-size-xxxs) solid var(--td-brand-color);
      background: var(--td-bg-color-component);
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
      margin-bottom: var(--td-comp-margin-xs);
      list-style: inherit;
    }

    :deep(li > p) {
      margin-bottom: var(--td-comp-margin-xs);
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
  border-bottom: 1px solid var(--td-component-stroke);
  cursor: pointer;
  transition: background 0.2s;

  &:hover {
    background: var(--td-bg-color-container-hover);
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
      background: var(--td-error-color);
    }
  }

  &__top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 6px;
  }

  &__time {
    color: var(--td-text-color-placeholder);
    font: var(--td-font-body-small);
  }

  &__title {
    color: var(--td-text-color-primary);
    font: var(--td-font-body-medium);
    margin-bottom: 4px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  &__summary {
    color: var(--td-text-color-secondary);
    font: var(--td-font-body-small);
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
  .t-dropdown__item-text {
    display: flex;
    align-items: center;
  }
}
</style>
