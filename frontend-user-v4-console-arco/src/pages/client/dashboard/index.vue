<template>
  <section class="client-dashboard">
    <div class="dashboard-sky" aria-hidden="true">
      <svg viewBox="-100 -100 200 200" class="dashboard-sky__rays">
        <g v-for="n in 24" :key="n" :transform="`rotate(${n * 15})`">
          <line x2="92" vector-effect="non-scaling-stroke" />
          <line
            :x1="30 + ((n * 17) % 39)"
            :x2="42 + ((n * 17) % 39)"
            stroke-width="2.4"
            vector-effect="non-scaling-stroke"
          />
        </g>
      </svg>
    </div>
    <header class="dashboard-intro">
      <div class="dashboard-intro__greeting">
        <h1 :aria-label="t('client.dashboard.title')">
          <span>{{ greetingText }}{{ t('client.dashboard.greetingSeparator') }}{{ displayName }}</span>
          <img :src="welcomeStar" width="14" height="14" alt="" class="dashboard-intro__star" />
        </h1>
        <span class="dashboard-intro__date">{{ todayDateText }}</span>
      </div>

      <nav class="dashboard-intro__nav" :aria-label="t('client.dashboard.title')">
        <router-link to="/client/dashboard">{{ t('layout.navigation.home') }}</router-link>
        <router-link v-for="item in primaryLinks" :key="item.path" :to="item.path">{{ item.label }}</router-link>
      </nav>
    </header>

    <loading-state :loading="loading" :text="t('client.dashboard.loading')">
      <div class="dashboard-content">
        <dashboard-notice :notices="recentNotices" />

        <div class="dashboard-main">
          <div class="dashboard-main__resources">
            <div
              class="dashboard-search"
              role="search"
              @focusin="searchFocused = true"
              @focusout="onSearchFocusOut"
              @keydown.esc.stop="clearSearch"
            >
              <a-input
                v-model="searchQuery"
                allow-clear
                :placeholder="t('client.dashboard.searchPlaceholder')"
                :input-attrs="{
                  'aria-label': t('client.dashboard.searchPlaceholder'),
                  'aria-controls': showSearchResults ? 'dashboard-search-results' : undefined,
                }"
                @press-enter="openSearchResult"
              >
                <template #prefix><search-icon aria-hidden="true" /></template>
              </a-input>
              <div v-if="showSearchResults" id="dashboard-search-results" class="dashboard-search__results">
                <nav v-if="searchResults.length" class="quick-grid" :aria-label="t('client.dashboard.searchResults')">
                  <router-link
                    v-for="item in searchResults"
                    :key="item.key"
                    :to="item.to"
                    class="quick-link"
                    @click="searchQuery = ''"
                  >
                    <component :is="item.icon || SearchIcon" aria-hidden="true" />
                    <span>{{ item.label }}</span>
                    <icon-right aria-hidden="true" />
                  </router-link>
                </nav>
                <p v-if="searchState === 'loading'" role="status">{{ t('common.loading') }}</p>
                <p v-else-if="searchState === 'error'" role="alert">{{ t('client.dashboard.instanceSearchFailed') }}</p>
                <p v-else-if="!searchResults.length" role="status">{{ t('layout.navigation.noResults') }}</p>
              </div>
            </div>

            <section class="dashboard-panel dashboard-resource-panel" :aria-label="t('layout.navigation.resources')">
              <dashboard-recent :links="quickLinks" />

              <a-tabs v-model:active-key="activeResourceTab" class="dashboard-resource-tabs">
                <template #extra>
                  <router-link to="/client/services" class="dashboard-text-link">
                    {{ t('client.dashboard.manageAll') }}
                    <icon-right aria-hidden="true" />
                  </router-link>
                </template>
                <a-tab-pane key="resources" :title="t('layout.navigation.resources')">
                  <div v-if="servicesState === 'error'" class="dashboard-retry">
                    <span role="alert">{{ t('client.dashboard.loadFailed') }}</span>
                    <a-button type="outline" @click="loadResources">{{ t('result.serverError.reload') }}</a-button>
                  </div>
                  <data-state
                    v-else
                    :loading="servicesState === 'loading'"
                    :loading-text="t('common.loading')"
                    :empty="!productCards.length"
                    :description="t('client.services.empty')"
                  >
                    <div class="product-grid">
                      <router-link
                        v-for="item in productCards.slice(0, 6)"
                        :key="item.key"
                        class="product-tile"
                        :to="item.to"
                      >
                        <span class="product-tile__icon" aria-hidden="true">
                          <template v-if="item.images">
                            <img
                              :src="item.images.light"
                              class="product-tile__image--light"
                              :width="item.images.size"
                              :height="item.images.size"
                              alt=""
                            />
                            <img
                              :src="item.images.dark"
                              class="product-tile__image--dark"
                              :width="item.images.size"
                              :height="item.images.size"
                              alt=""
                            />
                          </template>
                          <component :is="item.icon" v-else />
                        </span>
                        <span class="product-tile__content">
                          <strong>{{ item.title }}</strong>
                          <span>{{ item.countText }}</span>
                        </span>
                      </router-link>
                    </div>
                  </data-state>
                </a-tab-pane>
                <a-tab-pane key="quick" :title="t('client.dashboard.quickTitle')">
                  <nav class="quick-grid" :aria-label="t('client.dashboard.quickTitle')">
                    <router-link v-for="item in quickLinks" :key="item.path" :to="item.path" class="quick-link">
                      <component :is="item.icon" aria-hidden="true" />
                      <span>{{ item.label }}</span>
                      <icon-right aria-hidden="true" />
                    </router-link>
                  </nav>
                </a-tab-pane>
              </a-tabs>
            </section>
          </div>

          <dashboard-account
            :display-name="displayName"
            :finance-state="financeState"
            :finance-summary="financeSummary"
            :coupon-summary="couponSummary"
            :daily-expense-data="dailyExpenseData"
            :balance-logs-state="balanceLogsState"
            @retry="retryAccount"
          />
        </div>

        <div class="dashboard-secondary">
          <dashboard-status
            :overview="serviceOverview"
            :ready="servicesState === 'ready'"
            :expiring="expiringServiceCount"
            :expiring-path="expiringPath"
            :expiry-failed="expiryFailed"
            @retry="loadExpiring"
          />

          <section class="dashboard-panel" aria-labelledby="dashboard-todo">
            <header class="dashboard-panel__heading">
              <h2 id="dashboard-todo">{{ t('client.dashboard.todoTitle') }}</h2>
            </header>
            <div class="todo-list">
              <router-link
                v-for="item in todoItems"
                :key="item.key"
                class="todo-row"
                :to="item.path"
                :aria-label="
                  item.count === null
                    ? item.label
                    : item.count > 0
                      ? t('client.dashboard.todoAriaPending', { label: item.label, count: item.count })
                      : t('client.dashboard.todoAriaEmpty', { label: item.label })
                "
              >
                <span class="todo-row__left">
                  <component :is="item.icon" class="todo-row__icon" aria-hidden="true" />
                  <span>{{ item.label }}</span>
                </span>
                <span class="todo-row__count" :class="{ 'is-alert': (item.count ?? 0) > 0 }">
                  <error-circle-icon v-if="(item.count ?? 0) > 0" aria-hidden="true" />
                  {{ item.count ?? '--' }}
                </span>
                <icon-right class="todo-row__arrow" aria-hidden="true" />
              </router-link>
            </div>
          </section>

          <section class="dashboard-panel" aria-labelledby="dashboard-messages">
            <header class="dashboard-panel__heading">
              <h2 id="dashboard-messages">{{ t('client.dashboard.messageCenter') }}</h2>
              <router-link
                :to="activeNoticeTab === 'notice' ? '/client/notices' : '/client/help'"
                class="dashboard-text-link"
              >
                {{ t('layout.notice.viewAll') }}
              </router-link>
            </header>

            <a-tabs v-model:active-key="activeNoticeTab" class="message-tabs">
              <a-tab-pane key="notice" :title="t('client.dashboard.noticeTab')">
                <div v-if="recentNotices.length" class="message-list">
                  <router-link
                    v-for="item in recentNotices"
                    :key="item.id"
                    class="message-row"
                    :to="`/client/notices/${item.id}`"
                  >
                    <span class="message-row__title">{{ item.title }}</span>
                    <span class="message-row__time">{{ formatDate(item.publish_at || item.created_at) }}</span>
                  </router-link>
                </div>
                <a-empty v-else :description="t('client.dashboard.emptyNotices')" />
              </a-tab-pane>
              <a-tab-pane key="help" :title="t('client.dashboard.helpTab')">
                <div v-if="recentHelpArticles.length" class="message-list">
                  <router-link
                    v-for="item in recentHelpArticles"
                    :key="item.id"
                    class="message-row message-row--help"
                    :to="`/client/help/${item.id}`"
                  >
                    <img :src="helpDocument" width="24" height="24" alt="" />
                    <span class="message-row__title">{{ item.title }}</span>
                    <span class="message-row__time">{{ formatDate(item.publish_at || item.created_at) }}</span>
                  </router-link>
                </div>
                <a-empty v-else :description="t('client.dashboard.emptyHelp')" />
              </a-tab-pane>
            </a-tabs>
          </section>
        </div>

        <div class="chart-grid">
          <section class="dashboard-panel" aria-labelledby="dashboard-year-spend">
            <header class="dashboard-panel__heading">
              <h2 id="dashboard-year-spend">{{ t('client.dashboard.thisYearSpend') }}</h2>
              <div class="chart-meta">
                <span>{{ currentYearLabel }}</span>
                <span v-if="invoicesState === 'ready'">
                  {{ t('client.dashboard.totalLabel') }}
                  <strong
                    >{{ formatMoney(currentYearConsumptionTotal) }} {{ t('client.dashboard.currencyUnit') }}</strong
                  >
                </span>
              </div>
            </header>
            <div class="chart-body">
              <div v-if="invoicesState === 'error'" class="dashboard-retry">
                <span role="alert">{{ t('client.dashboard.loadFailed') }}</span>
                <a-button type="outline" @click="loadYearSpend">{{ t('result.serverError.reload') }}</a-button>
              </div>
              <data-state
                v-else
                :loading="invoicesState === 'loading'"
                :loading-text="t('common.loading')"
                :empty="!monthlyBarsHasData"
                :description="t('client.dashboard.emptyYearSpend')"
              >
                <div
                  class="bar-chart bar-chart--monthly"
                  role="group"
                  :aria-label="t('client.dashboard.thisYearSpendAria')"
                >
                  <a-tooltip
                    v-for="bar in monthlyBars"
                    :key="bar.key"
                    :content="bar.tooltip"
                    position="top"
                    :popup-visible="focusedBar === bar.key || undefined"
                  >
                    <div
                      class="bar-chart__slot"
                      tabindex="0"
                      role="img"
                      :aria-label="
                        bar.amountLabel
                          ? t('client.dashboard.monthlyBarAria', { label: bar.label, amount: bar.amountLabel })
                          : t('client.dashboard.monthlyBarAriaEmpty', { label: bar.label })
                      "
                      @focus="focusedBar = bar.key"
                      @blur="focusedBar = ''"
                      @keydown.esc="focusedBar = ''"
                    >
                      <span class="bar-chart__bar" :style="{ height: bar.height }"></span>
                      <span class="bar-chart__label" aria-hidden="true">{{ bar.month }}</span>
                    </div>
                  </a-tooltip>
                </div>
              </data-state>
            </div>
          </section>

          <section class="dashboard-panel" aria-labelledby="dashboard-recent-spend">
            <header class="dashboard-panel__heading">
              <h2 id="dashboard-recent-spend">{{ t('client.dashboard.last7DaysDailySpend') }}</h2>
              <div class="chart-meta">
                <span v-if="balanceLogsState === 'ready'">
                  {{ t('client.dashboard.totalLabel') }}
                  <strong>{{ formatMoney(last7DaysConsumptionTotal) }} {{ t('client.dashboard.currencyUnit') }}</strong>
                </span>
                <router-link to="/client/payments" class="dashboard-text-link">
                  {{ t('client.dashboard.spendDetails') }}
                </router-link>
              </div>
            </header>

            <div class="chart-body">
              <div v-if="balanceLogsState === 'error'" class="dashboard-retry">
                <span role="alert">{{ t('client.dashboard.loadFailed') }}</span>
                <a-button type="outline" @click="loadRecentSpend">{{ t('result.serverError.reload') }}</a-button>
              </div>
              <data-state
                v-else
                :loading="balanceLogsState === 'loading'"
                :loading-text="t('common.loading')"
                :empty="!dailyBarsHasData"
                :description="t('client.dashboard.emptyDailySpend')"
              >
                <div class="bar-chart" role="group" :aria-label="t('client.dashboard.last7DaysAria')">
                  <a-tooltip
                    v-for="bar in dailyBars"
                    :key="bar.date"
                    :content="bar.tooltip"
                    position="top"
                    :popup-visible="focusedBar === bar.date || undefined"
                  >
                    <div
                      class="bar-chart__slot"
                      tabindex="0"
                      role="img"
                      :aria-label="
                        t('client.dashboard.dailyBarAria', { label: bar.label, amount: formatMoney(bar.amount) })
                      "
                      @focus="focusedBar = bar.date"
                      @blur="focusedBar = ''"
                      @keydown.esc="focusedBar = ''"
                    >
                      <span class="bar-chart__bar" :style="{ height: bar.height }"></span>
                      <span class="bar-chart__label" aria-hidden="true">{{ bar.label }}</span>
                    </div>
                  </a-tooltip>
                </div>
              </data-state>
            </div>
          </section>
        </div>
      </div>
    </loading-state>
  </section>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import {
  IconDashboard as DashboardIcon,
  IconDesktop as ServerIcon,
  IconExclamationCircle as ErrorCircleIcon,
  IconFile as FileIcon,
  IconGift as GiftIcon,
  IconMessage as ServiceIcon,
  IconNotification as NotificationIcon,
  IconQuestionCircle as HelpCircleIcon,
  IconRight,
  IconSafe as MoneyIcon,
  IconSafe as WalletIcon,
  IconSearch as SearchIcon,
  IconTags as CouponIcon,
} from '@arco-design/web-vue/es/icon';
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';

import clientApi from '@/api/client';
import helpDocument from '@/assets/dashboard/help-document.png?no-inline';
import welcomeStar from '@/assets/dashboard/overview-star.png?no-inline';
import cloudServerLight from '@/assets/dashboard/resource-cloud-server.svg?url&no-inline';
import cloudServerDark from '@/assets/dashboard/resource-cloud-server-dark.svg?url&no-inline';
import lightweightDark from '@/assets/dashboard/resource-compute-dark.png?no-inline';
import lightweightLight from '@/assets/dashboard/resource-compute-light.png?no-inline';
import DataState from '@/components/state/DataState.vue';
import LoadingState from '@/components/state/LoadingState.vue';
import { useNoticeReadStatus } from '@/domains/content/useNoticeReadStatus';
import { useConsoleMenu } from '@/layouts/components/useConsoleMenu';
import { useConsoleSearch } from '@/layouts/components/useConsoleSearch';
import { t } from '@/locales';
import { useUserStore } from '@/store';
import type {
  BalanceLog,
  ClientUserInfo,
  ContentArticleRecord,
  CouponSummary,
  FinanceLedgerSummary,
  InvoiceRecord,
  ReferralOverviewPayload,
  ServiceOverviewGroup,
  ServiceOverviewPayload,
  TicketRecord,
} from '@/types/client';
import { getErrorMessage } from '@/utils/error';
import { formatMoney, formatShortDateTime as formatDate } from '@/utils/format';

import DashboardAccount from './DashboardAccount.vue';
import DashboardNotice from './DashboardNotice.vue';
import DashboardRecent from './DashboardRecent.vue';
import DashboardStatus from './DashboardStatus.vue';

const router = useRouter();
const userStore = useUserStore();
const { unreadCount, fetchUnreadCount } = useNoticeReadStatus();
const { destinations, label: menuLabel } = useConsoleMenu();

type LoadState = 'loading' | 'ready' | 'error';

const loading = ref(true);
const loadError = ref('');
const activeResourceTab = ref('resources');
const activeNoticeTab = ref<'notice' | 'help'>('notice');
const focusedBar = ref('');
const searchQuery = ref('');
const searchFocused = ref(false);
const balanceLogsDaily = ref<BalanceLog[]>([]);
const paidInvoices = ref<InvoiceRecord[]>([]);
const balanceLogsState = ref<LoadState>('loading');
const invoicesState = ref<LoadState>('loading');
const servicesState = ref<LoadState>('loading');
const financeState = ref<LoadState>('loading');
const recentNotices = ref<ContentArticleRecord[]>([]);
const recentHelpArticles = ref<ContentArticleRecord[]>([]);
const recentTickets = ref<TicketRecord[]>([]);
const financeSummary = ref<FinanceLedgerSummary>({
  cash_balance: '0.00',
  total_out: '0.00',
  recharge_in: '0.00',
  invoice_payment_out: '0.00',
  unpaid_count: 0,
  unpaid_amount: '0.00',
  total_invoices: 0,
});
const couponSummary = ref<CouponSummary>({
  total: 0,
  available: 0,
  used_up: 0,
  expired: 0,
});
const serviceOverview = ref<ServiceOverviewPayload>({
  total: 0,
  category_total: 0,
  list: [],
  catalog_types: [],
});

function isHandledError(error: unknown): error is { __handled: boolean } {
  return typeof error === 'object' && error !== null && '__handled' in error && Boolean(error.__handled);
}

function toNumber(value: unknown) {
  const normalized = Number(value);
  return Number.isFinite(normalized) ? normalized : 0;
}

function toDateText(value: Date) {
  const year = value.getFullYear();
  const month = String(value.getMonth() + 1).padStart(2, '0');
  const day = String(value.getDate()).padStart(2, '0');
  return `${year}-${month}-${day}`;
}

function last7DaysRange() {
  const now = new Date();
  const start = new Date(now);
  start.setDate(start.getDate() - 6);
  return {
    start_date: toDateText(start),
    end_date: toDateText(now),
  };
}

function currentMonthRange() {
  const now = new Date();
  const start = new Date(now.getFullYear(), now.getMonth(), 1);
  const end = new Date(now.getFullYear(), now.getMonth() + 1, 0);
  return {
    start_date: toDateText(start),
    end_date: toDateText(end),
  };
}

function resolvePagedList<T>(payload: { list?: T[] } | T[] | null | undefined): T[] {
  if (Array.isArray(payload)) return payload;
  if (Array.isArray(payload?.list)) return payload.list;
  return [];
}

function resolveProductMeta(item: ServiceOverviewGroup, key: string) {
  // 概览现在按一级分组分组，item.key 是一级分组 code（可能是 type_xxx），
  // 商品类型另存在 product_type 上，所以两边都要参与匹配，否则图标会全部退化成默认样式。
  const productType = String(item.product_type || '').toLowerCase();
  const title = String(item.title || item.name || item.product_type_label || '').toLowerCase();
  const matches = (businessType: string) =>
    key === businessType || productType === businessType || title.includes(businessType);

  if (title.includes('轻量') || title.includes('輕量') || title.includes('lighthouse')) {
    return { icon: ServerIcon, images: { light: lightweightLight, dark: lightweightDark, size: 48 } };
  }
  if (matches('cloud_server') || title.includes('云服务器') || title.includes('云服')) {
    return { icon: ServerIcon, images: { light: cloudServerLight, dark: cloudServerDark, size: 26 } };
  }
  if (matches('physical_machine') || matches('bare_metal') || title.includes('物理机') || title.includes('裸金属')) {
    return { icon: DashboardIcon };
  }
  if (matches('game_cloud') || title.includes('游戏云')) return { icon: DashboardIcon };
  if (matches('cloud_desktop') || title.includes('云电脑')) return { icon: HelpCircleIcon };
  if (matches('web_hosting') || title.includes('虚拟主机') || matches('cdn')) return { icon: ServiceIcon };
  return { icon: ServerIcon };
}

const userInfo = computed<ClientUserInfo>(() => (userStore.info || {}) as ClientUserInfo);
const displayName = computed(() =>
  String(
    userInfo.value.nickname ||
      userInfo.value.display_name ||
      userInfo.value.email ||
      userInfo.value.name ||
      t('client.dashboard.defaultAccountName'),
  ),
);
const currentYearLabel = computed(() => t('client.dashboard.yearLabel', { year: new Date().getFullYear() }));

const greetingText = computed(() => {
  const hour = new Date().getHours();
  if (hour < 6) return t('client.dashboard.greetingNight');
  if (hour < 9) return t('client.dashboard.greetingMorning');
  if (hour < 12) return t('client.dashboard.greetingForenoon');
  if (hour < 14) return t('client.dashboard.greetingNoon');
  if (hour < 18) return t('client.dashboard.greetingAfternoon');
  if (hour < 22) return t('client.dashboard.greetingEvening');
  return t('client.dashboard.greetingNight');
});

const todayDateText = computed(() => {
  const now = new Date();
  const weekDays = ['weekdaySun', 'weekdayMon', 'weekdayTue', 'weekdayWed', 'weekdayThu', 'weekdayFri', 'weekdaySat'];
  return t('client.dashboard.todayDate', {
    year: now.getFullYear(),
    month: now.getMonth() + 1,
    day: now.getDate(),
    weekday: t(`client.dashboard.${weekDays[now.getDay()]}`),
  });
});

const productCards = computed(() =>
  serviceOverview.value.list.flatMap((item) => {
    const key = String(item.key || item.product_type || '');
    if (!key) return [];
    return [
      {
        key,
        to: { path: '/client/services', query: { catalog_type: key } },
        title: String(item.title || item.name || item.product_type_label || t('client.dashboard.defaultProductTitle')),
        countText: t('client.dashboard.serviceCount', {
          count: item.count ?? Number(item.active_count || 0) + Number(item.pending_count || 0),
          active: Number(item.active_count || 0),
        }),
        ...resolveProductMeta(item, key),
      },
    ];
  }),
);

const dailyExpenseData = computed(() => {
  const days: { date: string; amount: number }[] = [];
  const now = new Date();
  for (let i = 6; i >= 0; i -= 1) {
    const date = new Date(now);
    date.setDate(date.getDate() - i);
    days.push({ date: toDateText(date), amount: 0 });
  }

  for (const entry of balanceLogsDaily.value) {
    const change = toNumber(entry.change_amount);
    if (change >= 0) continue;
    const dateStr = String(entry.created_at || '').slice(0, 10);
    const matched = days.find((item) => item.date === dateStr);
    if (matched) {
      matched.amount = Math.round((matched.amount + Math.abs(change)) * 100) / 100;
    }
  }

  return days;
});

const dailyBars = computed(() => {
  const amounts = dailyExpenseData.value.map((item) => item.amount);
  const max = Math.max(...amounts, 1);
  return dailyExpenseData.value.map((item) => ({
    ...item,
    height: item.amount > 0 ? `${Math.max(8, Math.round((item.amount / max) * 100))}%` : '0%',
    label: `${Number(item.date.slice(5, 7))}/${Number(item.date.slice(8, 10))}`,
    tooltip: t('client.dashboard.dailyBarTooltip', {
      date: item.date.slice(5).replace('-', '/'),
      amount: formatMoney(item.amount),
    }),
  }));
});

const dailyBarsHasData = computed(() => dailyExpenseData.value.some((item) => item.amount > 0));

const last7DaysConsumptionTotal = computed(
  () => Math.round(dailyExpenseData.value.reduce((sum, item) => sum + item.amount, 0) * 100) / 100,
);

const monthlyConsumptionData = computed(() => {
  const now = new Date();
  const year = now.getFullYear();
  const months: { key: string; label: string; month: number; amount: number; count: number }[] = [];
  for (let m = 0; m < 12; m += 1) {
    const key = `${year}-${String(m + 1).padStart(2, '0')}`;
    months.push({
      key,
      label: t('client.dashboard.monthLabel', { month: String(m + 1).padStart(2, '0') }),
      month: m + 1,
      amount: 0,
      count: 0,
    });
  }

  for (const invoice of paidInvoices.value) {
    const date = String(invoice.paid_at || invoice.created_at || '');
    if (!date.startsWith(`${year}-`)) continue;
    const monthKey = date.slice(0, 7); // YYYY-MM
    const target = months.find((item) => item.key === monthKey);
    if (!target) continue;
    const amount = toNumber(invoice.paid_amount || invoice.amount);
    target.amount = Math.round((target.amount + amount) * 100) / 100;
    target.count += 1;
  }
  return months;
});

const monthlyBars = computed(() => {
  const amounts = monthlyConsumptionData.value.map((item) => item.amount);
  const max = Math.max(...amounts, 1);
  return monthlyConsumptionData.value.map((item) => ({
    ...item,
    height: item.amount > 0 ? `${Math.max(8, Math.round((item.amount / max) * 100))}%` : '0%',
    amountLabel: item.amount > 0 ? formatMoney(item.amount) : '',
    tooltip: t('client.dashboard.monthlyBarTooltip', {
      label: item.label,
      amount: formatMoney(item.amount),
      count: item.count,
    }),
  }));
});

const monthlyBarsHasData = computed(() => monthlyConsumptionData.value.some((item) => item.amount > 0));
const currentYearConsumptionTotal = computed(
  () => Math.round(monthlyConsumptionData.value.reduce((sum, item) => sum + item.amount, 0) * 100) / 100,
);

const expiringPath = { path: '/client/services', query: { quick_filter: 'expiring_7d' } };
const expiringServiceCount = ref<number | null>(null);
const expiryFailed = ref(false);

async function loadExpiring() {
  if (!destinations.value.has('/client/services')) return;
  expiryFailed.value = false;
  expiringServiceCount.value = null;
  try {
    // 与点开后的列表使用同一筛选，避免分组统计混入已过期的已开通实例。
    const { data } = await clientApi.services({ ...expiringPath.query, page: 1, page_size: 1 });
    if (!Number.isInteger(data.total)) throw new Error(t('client.dashboard.loadFailed'));
    expiringServiceCount.value = data.total;
  } catch {
    expiryFailed.value = true;
  }
}

function retryAccount() {
  if (financeState.value === 'error') void loadFinanceSummary();
  if (balanceLogsState.value === 'error') void loadRecentSpend();
}

const openTicketCount = computed(() => recentTickets.value.filter((item) => Number(item.status) !== 3).length);

const todoItems = computed(() => [
  {
    key: 'invoice',
    label: t('client.dashboard.todoUnpaidInvoices'),
    count: financeState.value === 'ready' ? Number(financeSummary.value.unpaid_count || 0) : null,
    path: '/client/invoices',
    icon: FileIcon,
  },
  {
    key: 'ticket',
    label: t('client.dashboard.todoOpenTickets'),
    count: openTicketCount.value,
    path: '/client/tickets',
    icon: ServiceIcon,
  },
  {
    key: 'renew',
    label: t('client.dashboard.todoExpiringServices'),
    count: expiringServiceCount.value,
    path: expiringPath,
    icon: ServerIcon,
  },
  {
    key: 'notice',
    label: t('client.dashboard.todoUnreadNotices'),
    count: unreadCount.value,
    path: '/client/notices',
    icon: NotificationIcon,
  },
]);

const quickLinks = computed(() =>
  [
    { label: t('client.dashboard.quickMyServices'), path: '/client/services', icon: ServerIcon },
    { label: t('client.dashboard.quickInvoiceRecords'), path: '/client/invoices', icon: FileIcon },
    { label: t('client.dashboard.quickPaymentRecords'), path: '/client/payments', icon: MoneyIcon },
    { label: t('client.dashboard.quickTicketSupport'), path: '/client/tickets', icon: ServiceIcon },
    { label: t('client.dashboard.quickTopUp'), path: '/client/recharge', icon: WalletIcon },
    { label: t('client.dashboard.quickHelpCenter'), path: '/client/help', icon: HelpCircleIcon },
    { label: t('client.dashboard.quickCoupons'), path: '/client/coupons', icon: CouponIcon },
    { label: t('client.dashboard.quickReferral'), path: '/client/referral', icon: GiftIcon },
  ].filter((item) => destinations.value.has(item.path)),
);

const primaryLinks = computed(() =>
  ['/client/services', '/client/invoices', '/client/tickets'].flatMap((path) => {
    const item = destinations.value.get(path);
    return item ? [{ path, label: menuLabel(item) }] : [];
  }),
);
const searchKey = computed(() => searchQuery.value.trim().toLocaleLowerCase());
const showSearchResults = computed(() => searchFocused.value && Boolean(searchKey.value));
const { menuMatches, instanceMatches, searchState } = useConsoleSearch(searchQuery, searchFocused);

const searchResults = computed(() => {
  if (!showSearchResults.value) return [];
  const resources = destinations.value.has('/client/services')
    ? productCards.value
        .filter((item) => item.title.toLocaleLowerCase().includes(searchKey.value))
        .map((item) => ({
          key: `resource:${item.key}`,
          label: item.title,
          to: router.resolve(item.to).fullPath,
          icon: item.icon,
        }))
    : [];
  return [...resources, ...instanceMatches.value, ...menuMatches.value].slice(0, 12);
});

function onSearchFocusOut(event: FocusEvent) {
  const container = event.currentTarget as HTMLElement;
  if (!(event.relatedTarget instanceof Node) || !container.contains(event.relatedTarget)) searchFocused.value = false;
}

function clearSearch(event: KeyboardEvent) {
  searchQuery.value = '';
  (event.currentTarget as HTMLElement).querySelector('input')?.focus();
}

function openSearchResult() {
  const first = searchResults.value[0];
  if (!first) return;
  searchQuery.value = '';
  void router.push(first.to);
}

async function loadResources() {
  servicesState.value = 'loading';
  try {
    const { data } = await clientApi.groupedOverview();
    serviceOverview.value = Array.isArray(data?.list)
      ? data
      : { total: 0, category_total: 0, list: [], catalog_types: [] };
    servicesState.value = 'ready';
  } catch {
    servicesState.value = 'error';
  }
}

async function loadFinanceSummary() {
  financeState.value = 'loading';
  try {
    const { data } = await clientApi.financeLedgerSummary(currentMonthRange());
    financeSummary.value = { ...financeSummary.value, ...data };
    financeState.value = 'ready';
  } catch {
    financeState.value = 'error';
  }
}

async function loadYearSpend() {
  invoicesState.value = 'loading';
  const currentYear = new Date().getFullYear();
  try {
    const response = await clientApi.invoices({
      page: 1,
      page_size: 100,
      status: 1,
      start_date: `${currentYear}-01-01`,
      end_date: `${currentYear}-12-31`,
    });
    paidInvoices.value = resolvePagedList(response.data);
    invoicesState.value = 'ready';
  } catch {
    invoicesState.value = 'error';
  }
}

async function loadRecentSpend() {
  balanceLogsState.value = 'loading';
  try {
    const response = await clientApi.balanceLogs({ ...last7DaysRange(), page_size: 200 });
    balanceLogsDaily.value = resolvePagedList(response.data);
    balanceLogsState.value = 'ready';
  } catch {
    balanceLogsState.value = 'error';
  }
}

async function loadDashboard() {
  loading.value = true;

  try {
    await userStore.getUserInfo().catch(() => {});

    void loadExpiring();
    // 首屏核心数据：余额、服务概览、待办项、公告（优先加载）
    const [noticesRes, ticketsRes, couponsRes, referralRes, financeRes, serviceOverviewRes] = await Promise.allSettled([
      clientApi.notices({ page: 1, page_size: 5 }),
      clientApi.tickets({ page: 1, page_size: 5 }),
      clientApi.couponsSummary(),
      clientApi.referralOverview(),
      loadResources(),
      loadFinanceSummary(),
    ]);

    // 处理首屏数据
    if (noticesRes.status === 'fulfilled') {
      recentNotices.value = resolvePagedList(noticesRes.value.data);
    }
    if (ticketsRes.status === 'fulfilled') {
      recentTickets.value = resolvePagedList(ticketsRes.value.data);
    }
    if (couponsRes.status === 'fulfilled') {
      couponSummary.value = {
        ...couponSummary.value,
        ...(couponsRes.value.data || {}),
      };
    }
    if (referralRes.status === 'fulfilled') {
      const data: ReferralOverviewPayload = referralRes.value.data || {};
      const availableCoupons = Number(data.available_coupons || 0);
      if (availableCoupons > Number(couponSummary.value.available || 0)) {
        couponSummary.value.available = availableCoupons;
      }
    }

    // 六个核心请求全部失败 = 这不是「没数据」而是接口挂了，必须给失败态和重试入口。
    // 只有部分失败时保留已拿到的内容（例如公告加载失败不该挡住余额与实例）。
    const coreResults = [noticesRes, ticketsRes, financeRes, couponsRes, serviceOverviewRes, referralRes];
    if (coreResults.every((item) => item.status === 'rejected')) {
      loadError.value = getErrorMessage(
        (coreResults[0] as PromiseRejectedResult).reason,
        t('client.dashboard.loadFailed'),
      );
      loading.value = false;
      return;
    }

    // 首屏核心数据加载完成（总览卡片 + 产品概览 + 待办项）
    loading.value = false;

    // 次屏请求独立更新，单个图表失败不会阻塞其余内容。
    void loadYearSpend();
    void loadRecentSpend();
    void fetchUnreadCount(true);
    void clientApi
      .helpArticles({ page: 1, page_size: 10 })
      .then((response) => {
        recentHelpArticles.value = resolvePagedList(response.data);
      })
      .catch(() => {});
  } catch (error: unknown) {
    loading.value = false;
    if (!isHandledError(error)) {
      Message.error(getErrorMessage(error, t('client.dashboard.loadFailed')));
    }
  }
}

onMounted(() => {
  void loadDashboard();
});
</script>
<style scoped lang="less">
.client-dashboard {
  --dashboard-gap: 20px;
  --dashboard-panel-inset: 23px;
  --dashboard-inset: 32px;
  --dashboard-background: #f7f8fb;
  --dashboard-pill: #fcfcfd;
  --dashboard-pill-border: #f0f2f5;

  position: relative;
  isolation: isolate;
  min-width: 0;
  min-height: calc(100dvh - var(--fs-header-offset));
  margin: calc(-1 * var(--fs-content-inset));
  padding: 0 var(--dashboard-inset) 32px;
  color: var(--fs-nav-ink);
  background: var(--dashboard-background) url('../../../assets/dashboard/overview-welcome.png') center top / 100% auto
    no-repeat;
  font: 400 12px / 20px var(--fs-nav-font);
}

body[arco-theme='dark'] .client-dashboard {
  --dashboard-background: var(--color-bg-1);
  --dashboard-pill: var(--color-fill-1);
  --dashboard-pill-border: var(--fs-nav-rule);

  background-image: none;

  .dashboard-sky {
    display: none;
  }
}

.dashboard-sky {
  position: absolute;
  z-index: -1;
  inset: 0 0 auto;
  height: 480px;
  overflow: hidden;
  pointer-events: none;

  &::before {
    position: absolute;
    inset: 0;
    background: radial-gradient(circle, rgb(255 255 255 / 76%) 1px, transparent 1.5px) 0 0 / 16px 16px;
    mask-image: radial-gradient(74% 48% at 64% -9%, black 18%, transparent 82%);
    animation: sky-dots 0.9s ease-out 0.35s both;
    content: '';
  }

  &__rays {
    position: absolute;
    top: -324px;
    left: calc(95% - 315px);
    width: 630px;
    height: 630px;
    stroke: rgb(255 255 255 / 62%);
    animation: sky-turn 36s linear infinite;
  }
}

@keyframes sky-dots {
  from {
    opacity: 0;
  }
}

@keyframes sky-turn {
  to {
    transform: rotate(1turn);
  }
}

.dashboard-intro {
  padding: 24px 0 16px;
}

.dashboard-intro__greeting {
  display: flex;
  flex-wrap: wrap;
  gap: 6px 16px;
  align-items: center;
  justify-content: space-between;

  h1 {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 8px;
    align-items: center;
    min-width: 0;
    margin: 0;
    color: var(--fs-nav-ink);
    font: 500 20px / 28px var(--fs-nav-font);
    overflow-wrap: anywhere;
  }
}

.dashboard-intro__star {
  flex: none;
  object-fit: cover;
  object-position: top;
  align-self: flex-start;
  margin-top: 4px;
}

.dashboard-intro__date {
  color: var(--fs-nav-secondary);
}

.dashboard-intro__nav {
  display: flex;
  flex-wrap: wrap;
  gap: 0 32px;
  min-height: 40px;
  margin-top: 24px;

  a {
    display: inline-flex;
    align-items: center;
    min-height: 40px;
    border-bottom: 2px solid transparent;
    color: var(--fs-nav-secondary);
    font-size: 14px;
    line-height: 22px;
    text-decoration: none;

    &:hover,
    &[aria-current='page'] {
      color: var(--fs-nav-ink);
      border-color: var(--fs-nav-ink);
    }

    &[aria-current='page'] {
      font-weight: 500;
    }
  }
}

.dashboard-content,
.dashboard-main,
.dashboard-main__resources,
.dashboard-secondary,
.chart-grid {
  display: grid;
  gap: var(--dashboard-gap);
  min-width: 0;
}

.dashboard-main {
  grid-template-columns: minmax(0, 2fr) minmax(18rem, 1fr);
}

.dashboard-main__resources {
  grid-template-rows: auto 1fr;
}

.dashboard-secondary {
  grid-template-columns: repeat(3, minmax(0, 1fr));

  > .dashboard-panel {
    min-height: 240px;
  }
}

.chart-grid {
  grid-template-columns: repeat(2, minmax(0, 1fr));
}

.dashboard-panel {
  min-width: 0;
  padding: var(--dashboard-panel-inset);
  border: 1px solid var(--fs-nav-surface);
  background: var(--fs-nav-surface);
}

.dashboard-panel__heading {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 12px;
  align-items: center;
  justify-content: space-between;
  min-height: 24px;
  margin-bottom: 12px;

  h2 {
    min-width: 0;
    margin: 0;
    color: var(--fs-nav-ink);
    font-size: 14px;
    font-weight: 500;
    line-height: 24px;
    overflow-wrap: anywhere;
  }
}

.dashboard-text-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: var(--fs-nav-accent);
  text-decoration: none;
  overflow-wrap: anywhere;

  &:hover {
    color: var(--fs-nav-accent-hover);
    text-decoration: underline;
  }
}

.client-dashboard :is(a, button):focus-visible {
  outline: 2px solid var(--fs-nav-accent);
  outline-offset: 2px;
}

.dashboard-search {
  position: relative;
  min-width: 0;

  :deep(.arco-input-wrapper) {
    box-sizing: border-box;
    min-height: 56px;
    padding: 0 22px;
    border: 1px solid var(--fs-nav-surface);
    background: var(--fs-nav-surface);
    transition: border-color 200ms ease;

    &:hover,
    &:focus-within {
      border-color: var(--fs-nav-accent);
    }
  }

  :deep(.arco-input-prefix) {
    margin-right: 12px;
    color: var(--fs-nav-secondary);
    font-size: 16px;
  }

  :deep(.arco-input) {
    color: var(--fs-nav-ink);
    font: 400 14px / 22px var(--fs-nav-font);

    &::placeholder {
      color: var(--fs-nav-placeholder);
    }
  }
}

.dashboard-search__results {
  position: absolute;
  z-index: 3;
  inset: calc(100% + 4px) 0 auto;
  max-height: min(360px, 60dvh);
  padding: 16px;
  overflow-y: auto;
  border: 1px solid var(--fs-nav-rule);
  background: var(--fs-nav-surface);
  box-shadow: 0 8px 24px rgb(0 0 0 / 12%);

  p {
    margin: 0;
    color: var(--fs-nav-secondary);
  }
}

.dashboard-resource-panel {
  min-height: 248px;
  padding-inline: max(12px, calc(var(--dashboard-panel-inset) - 8px));
}

.dashboard-resource-tabs,
.message-tabs {
  :deep(.arco-tabs-nav::before) {
    background: var(--fs-nav-rule);
  }

  :deep(.arco-tabs-tab) {
    color: var(--fs-nav-secondary);
    font-family: var(--fs-nav-font);
  }

  :deep(.arco-tabs-tab-active),
  :deep(.arco-tabs-tab:hover) {
    color: var(--fs-nav-ink);
  }

  :deep(.arco-tabs-tab-active) {
    font-weight: 500;
  }

  :deep(.arco-tabs-nav-ink) {
    background: var(--fs-nav-ink);
  }

  :deep(.arco-tabs-tab:first-child) {
    margin-left: 0;
  }
}

.dashboard-resource-tabs {
  :deep(.arco-tabs-nav) {
    padding-inline: 8px;
  }
  :deep(.arco-tabs-content) {
    padding-top: 16px;
  }
}

.quick-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 8px;
  padding-inline: 8px;
}

.product-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px 16px;
}

.product-tile,
.todo-row,
.quick-link,
.message-row {
  min-width: 0;
  color: var(--fs-nav-ink);
  text-decoration: none;
  overflow-wrap: anywhere;
  transition:
    background-color 0.15s ease,
    color 0.15s ease;

  &:hover {
    background: var(--fs-nav-hover);
    color: var(--fs-nav-accent);
  }
}

.quick-link,
.product-tile,
.todo-row,
.message-row {
  display: flex;
  gap: 8px;
  align-items: center;
  padding: 8px;
}

.quick-link {
  min-height: max(40px, var(--fs-control-height));
  padding-inline: 12px;
  background: var(--fs-nav-hover);

  span {
    flex: 1 1 0;
    min-width: 0;
  }

  svg {
    flex: 0 0 16px;
    color: var(--fs-nav-secondary);
    font-size: 16px;
  }

  &:hover {
    background: var(--fs-nav-selected);
  }
}

.todo-row,
.message-row {
  border-bottom: 1px solid var(--dashboard-pill-border);
}

.product-tile {
  gap: 24px;
  min-height: 64px;
}

.product-tile__icon {
  display: grid;
  flex: 0 0 48px;
  place-items: center;
  height: 48px;
  color: var(--fs-nav-secondary);
  background: var(--fs-nav-hover);
  font-size: 24px;
}

.product-tile__image--dark,
body[arco-theme='dark'] .product-tile__image--light {
  display: none;
}

body[arco-theme='dark'] .product-tile__image--dark {
  display: block;
}

.product-tile__content {
  display: grid;
  flex: 1 1 0;
  gap: 2px;
  min-width: 0;

  strong {
    font-size: 14px;
    font-weight: 500;
    line-height: 22px;
  }

  span {
    color: var(--fs-nav-secondary);
  }
}

.todo-row__arrow {
  flex: 0 0 12px;
  color: var(--fs-nav-muted-icon);
  font-size: 12px;
}

.todo-row {
  min-height: max(38px, var(--fs-control-height));
  padding-inline: 4px;
}

.todo-row__left,
.todo-row__count {
  display: flex;
  gap: 8px;
  align-items: center;
}

.todo-row__left {
  flex: 1 1 0;
  min-width: 0;
}

.todo-row__icon {
  flex: 0 0 16px;
  color: var(--fs-nav-secondary);
  font-size: 16px;
}

.todo-row__count {
  gap: 4px;
  color: var(--fs-nav-secondary);
  font-variant-numeric: tabular-nums;

  &.is-alert {
    color: rgb(var(--danger-6));
  }
}

.chart-meta {
  display: flex;
  flex-wrap: wrap;
  gap: 0 8px;
  align-items: center;
  color: var(--fs-nav-secondary);

  strong {
    color: var(--fs-nav-ink);
  }
}

.chart-body {
  display: grid;
  align-items: center;
  min-height: 11.5rem;
  padding-block: 12px;
}

.dashboard-retry {
  display: grid;
  gap: 8px;
  justify-items: center;
  padding-block: 10px;
  color: var(--fs-nav-secondary);
  text-align: center;
}

.bar-chart {
  --chart-guide: var(--color-border-1);

  display: grid;
  grid-template-columns: repeat(7, minmax(0, 1fr));
  gap: 4px;
  height: 8rem;
  margin-bottom: 20px;
  border-bottom: 1px solid var(--color-border-2);
  background: repeating-linear-gradient(to top, transparent 0 calc(25% - 1px), var(--chart-guide) calc(25% - 1px) 25%);

  &--monthly {
    grid-template-columns: repeat(12, minmax(0, 1fr));
  }
}

.bar-chart__slot {
  position: relative;
  display: flex;
  align-items: flex-end;
  justify-content: center;
  min-width: 0;

  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
    outline-offset: -2px;
  }
}

.bar-chart__bar {
  width: min(64%, 28px);
  background: var(--fs-nav-accent);
}

.bar-chart__label {
  position: absolute;
  top: calc(100% + 4px);
  color: var(--fs-nav-secondary);
  font-size: 12px;
  line-height: 1.2;
  white-space: nowrap;
}

.message-row {
  min-height: max(38px, var(--fs-control-height));
  padding-inline: 4px;

  img {
    flex: none;
  }
}

.message-row__title {
  flex: 1 1 0;
  min-width: 0;
}

.message-row__time {
  color: var(--fs-nav-secondary);
  white-space: nowrap;
}

@media (width <= 1224px) {
  .product-tile {
    gap: 12px;
  }
}

@media (width <= 1060px) {
  .product-grid,
  .quick-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (width <= 900px) {
  .dashboard-main,
  .dashboard-secondary {
    grid-template-columns: minmax(0, 1fr);
  }

  .dashboard-resource-panel,
  .dashboard-secondary > .dashboard-panel {
    min-height: 0;
  }
}

@media (width <= 768px) {
  .client-dashboard {
    --dashboard-gap: 12px;
    --dashboard-panel-inset: 15px;
    --dashboard-inset: 12px;

    background-size: auto 132px;
  }

  .dashboard-intro {
    padding: 18px 0 4px;
  }

  .dashboard-intro__nav {
    gap: 0 16px;
    margin-top: 8px;
  }

  .dashboard-intro__nav a,
  .dashboard-text-link {
    min-height: 44px;
  }

  .dashboard-search :deep(.arco-input) {
    font-size: 16px;
  }

  .dashboard-resource-tabs,
  .message-tabs {
    :deep(.arco-tabs-tab) {
      min-height: 44px;
    }
  }

  .chart-grid {
    grid-template-columns: minmax(0, 1fr);
  }

  .product-grid {
    gap: 4px;
  }

  .message-row {
    display: grid;
    row-gap: 2px;
    align-content: center;
  }

  .message-row--help {
    grid-template-columns: auto minmax(0, 1fr);

    img {
      grid-row: span 2;
    }
    .message-row__time {
      grid-column: 2;
    }
  }
}

@media (width <= 360px) {
  .product-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

@media (prefers-reduced-motion: reduce) {
  .dashboard-sky::before,
  .dashboard-sky__rays {
    animation: none;
  }

  .dashboard-search :deep(.arco-input-wrapper),
  .product-tile,
  .todo-row,
  .quick-link,
  .message-row {
    transition: none;
  }
}
</style>
