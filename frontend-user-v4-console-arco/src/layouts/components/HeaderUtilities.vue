<template>
  <nav
    ref="root"
    class="header-utility-links"
    :aria-label="t('layout.navigation.shortcuts')"
    :style="{
      '--utility-anchor-bottom': `${bottom}px`,
      '--utility-space-right': `${viewportWidth - left}px`,
    }"
  >
    <div
      v-for="utility in utilities"
      :key="utility.key"
      class="header-utility"
      @pointerenter="enterUtility(utility.key, $event)"
      @pointerleave="leaveUtility(utility.key, $event)"
      @focusout="leaveFocus(utility.key, $event)"
    >
      <button
        :id="triggerId(utility.key)"
        class="header-utility-trigger"
        type="button"
        :aria-expanded="open === utility.key"
        :aria-controls="open === utility.key ? panelId(utility.key) : undefined"
        @pointermove="scheduleHover(utility.key, $event)"
        @click="toggleUtility(utility.key)"
        @keydown="handleTriggerKey(utility.key, $event)"
      >
        {{ utility.name }}
      </button>

      <div
        v-if="open === utility.key"
        :id="panelId(utility.key)"
        class="header-utility-panel"
        :class="`header-utility-panel--${utility.key}`"
        role="group"
        :aria-labelledby="triggerId(utility.key)"
        @keydown="handlePanelKey($event)"
      >
        <div v-if="utility.key === 'cost'" class="header-utility-balance">
          <div class="header-utility-balance-detail">
            <div>{{ t('client.dashboard.accountBalance') }}</div>
            <div class="header-utility-balance-value">
              <strong :aria-hidden="balanceHidden || undefined">{{ formattedBalance }}</strong>
              <span v-if="balanceHidden" class="sr-only">{{ t('client.dashboard.balanceHidden') }}</span>
              <button
                v-if="accountId"
                class="header-utility-eye"
                type="button"
                :title="balanceToggleLabel"
                :aria-label="balanceToggleLabel"
                @click="toggleBalance"
              >
                <icon-eye-invisible v-if="balanceHidden" aria-hidden="true" />
                <icon-eye v-else aria-hidden="true" />
              </button>
            </div>
          </div>
          <router-link v-if="recharge" class="header-utility-recharge" :to="recharge" @click="dismiss">
            {{ t('client.dashboard.onlineRecharge') }}
          </router-link>
        </div>

        <ul v-for="group in utility.groups" :key="group[0].path" class="header-utility-group">
          <li v-for="item in group" :key="item.path">
            <router-link class="header-utility-row" :to="item.path" @click="dismiss">
              <component :is="item.icon" aria-hidden="true" />
              <span>{{ item.name }}</span>
            </router-link>
          </li>
        </ul>
      </div>
    </div>
  </nav>
</template>
<script setup lang="ts">
import {
  IconEye,
  IconEyeInvisible,
  IconFile,
  IconHistory,
  IconList,
  IconMessage,
  IconNotification,
  IconQuestionCircle,
  IconTags,
  IconUndo,
} from '@arco-design/web-vue/es/icon';
import { useElementBounding, useEventListener, useWindowSize } from '@vueuse/core';
import { computed, nextTick, onBeforeUnmount, ref, useId, watch } from 'vue';
import { useRoute } from 'vue-router';

import { useMediaQuery } from '@/composables/useMediaQuery';
import { useBalanceVisibility } from '@/domains/finance/useBalanceVisibility';
import { t } from '@/locales';

import { useConsoleMenu } from './useConsoleMenu';

type Utility = 'support' | 'cost';

const props = defineProps<{ formattedBalance: string; hoverBlocked: boolean }>();
const open = defineModel<Utility | null>({ required: true });
const root = ref<HTMLElement | null>(null);
const id = `header-utility-${useId()}`;
const triggerId = (key: Utility) => `${id}-${key}-trigger`;
const panelId = (key: Utility) => `${id}-${key}-panel`;
const panelFor = (key: Utility) => document.getElementById(panelId(key));
const narrow = useMediaQuery('(width < 980px)');
const { bottom, left } = useElementBounding(root);
const { width: viewportWidth } = useWindowSize({ includeScrollbar: false });
const route = useRoute();
const { destinations, label } = useConsoleMenu();
const { accountId, balanceHidden, toggleBalance } = useBalanceVisibility();
const balanceToggleLabel = computed(() =>
  t(balanceHidden.value ? 'client.dashboard.showBalance' : 'client.dashboard.hideBalance'),
);

const menuGroups = {
  support: [
    [
      { path: '/client/tickets', icon: IconMessage },
      { path: '/client/help', icon: IconQuestionCircle },
      { path: '/client/notices', icon: IconNotification },
    ],
  ],
  cost: [
    [
      { path: '/client/invoices', icon: IconFile },
      { path: '/client/orders', icon: IconList },
      { path: '/client/payments', icon: IconHistory },
    ],
    [{ path: '/client/coupons', icon: IconTags }],
    [{ path: '/client/refunds', icon: IconUndo }],
  ],
};

function destinationLabel(path: string) {
  const item = destinations.value.get(path);
  return item ? label(item) : '';
}

const recharge = computed(() => {
  const path = '/client/recharge';
  return destinationLabel(path) ? path : null;
});
const utilities = computed(() =>
  (['support', 'cost'] as const).flatMap((key) => {
    const groups = menuGroups[key]
      .map((group) =>
        group.flatMap((item) => {
          const name = destinationLabel(item.path);
          return name ? [{ ...item, name }] : [];
        }),
      )
      .filter((group) => group.length > 0);
    if (key === 'support' && !groups.length) return [];
    const name = key === 'support' ? t('layout.navigation.support') : t('layout.navigation.cost');
    return [{ key, name, groups }];
  }),
);

const HOVER_OPEN_DELAY = 400;
const HOVER_CLOSE_DELAY = 180;
let hoverTimer: number | undefined;
let closeTimer: number | undefined;
let hoverAttempt: Utility | null = null;
let pointerDownTarget: Node | null = null;

function cancelHover() {
  window.clearTimeout(hoverTimer);
  hoverTimer = undefined;
}

function cancelClose() {
  window.clearTimeout(closeTimer);
  closeTimer = undefined;
}

function dismiss() {
  cancelHover();
  cancelClose();
  if (open.value !== null) open.value = null;
}

function scheduleHover(key: Utility, event: PointerEvent) {
  // 布局变化也会触发进入事件，只有鼠标实际移动且停留才打开浮层。
  if (
    event.pointerType !== 'mouse' ||
    event.buttons ||
    hoverAttempt === key ||
    props.hoverBlocked ||
    narrow.value ||
    open.value === key
  ) {
    return;
  }
  hoverAttempt = key;
  cancelHover();
  hoverTimer = window.setTimeout(() => {
    hoverTimer = undefined;
    if (props.hoverBlocked || narrow.value || !utilities.value.some((utility) => utility.key === key)) return;
    if (open.value && panelFor(open.value)?.querySelector(':focus-visible')) return;
    open.value = key;
  }, HOVER_OPEN_DELAY);
}

function enterUtility(key: Utility, event: PointerEvent) {
  if (event.pointerType === 'mouse' && open.value === key) cancelClose();
}

function leaveUtility(key: Utility, event: PointerEvent) {
  if (event.pointerType !== 'mouse') return;
  if (hoverAttempt === key) {
    hoverAttempt = null;
    cancelHover();
  }
  if (open.value !== key) return;
  cancelClose();
  closeTimer = window.setTimeout(() => {
    closeTimer = undefined;
    // 移向另一个按钮时，旧浮层关闭不应中断新按钮的悬停计时。
    if (open.value === key && !panelFor(key)?.querySelector(':focus-visible')) open.value = null;
  }, HOVER_CLOSE_DELAY);
}

function toggleUtility(key: Utility) {
  if (open.value === key) {
    dismiss();
    return;
  }
  cancelHover();
  cancelClose();
  open.value = key;
}

function leaveFocus(key: Utility, event: FocusEvent) {
  if (open.value !== key) return;
  const group = event.currentTarget as HTMLElement;
  // 点击浮层内的空白或滚动条可能没有新的焦点，不能当作焦点已移出。
  const next = event.relatedTarget instanceof Node ? event.relatedTarget : pointerDownTarget;
  if (!group.contains(next)) dismiss();
}

function panelActions(panel: HTMLElement | null) {
  return Array.from(panel?.querySelectorAll<HTMLElement>('a[href], button:not([disabled])') ?? []);
}

function handleTriggerKey(key: Utility, event: KeyboardEvent) {
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
  event.preventDefault();
  cancelHover();
  cancelClose();
  open.value = key;
  void nextTick(() => {
    if (open.value !== key) return;
    const actions = panelActions(panelFor(key));
    actions[event.key === 'ArrowDown' ? 0 : actions.length - 1]?.focus();
  });
}

function handlePanelKey(event: KeyboardEvent) {
  if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
  const actions = panelActions(event.currentTarget as HTMLElement);
  const index = actions.indexOf(document.activeElement as HTMLElement);
  if (index < 0) return;
  const step = event.key === 'ArrowDown' ? 1 : -1;
  event.preventDefault();
  actions[(index + step + actions.length) % actions.length]?.focus();
}

useEventListener(
  'pointerdown',
  (event) => {
    pointerDownTarget = event.target instanceof Node ? event.target : null;
    if (!root.value?.contains(pointerDownTarget)) dismiss();
  },
  { capture: true },
);

useEventListener(
  ['pointerup', 'pointercancel'],
  () => {
    pointerDownTarget = null;
  },
  { capture: true },
);

useEventListener('keydown', (event) => {
  if (event.key !== 'Escape') return;
  cancelHover();
  const key = open.value;
  if (!key || event.defaultPrevented) return;
  event.preventDefault();
  dismiss();
  document.getElementById(triggerId(key))?.focus();
});

watch(
  () => props.hoverBlocked,
  (blocked) => {
    if (blocked) cancelHover();
  },
);
watch(open, (key) => {
  if (key) cancelHover();
  cancelClose();
});
watch(
  [open, narrow, utilities],
  ([key, hidden, available]) => {
    if (hidden || (key && !available.some((utility) => utility.key === key))) dismiss();
  },
  { immediate: true },
);
watch(() => route.fullPath, dismiss);
onBeforeUnmount(dismiss);
</script>
<style lang="less" scoped>
.header-utility-links {
  display: flex;
  align-self: stretch;
  flex: 0 0 auto;
  color: var(--fs-nav-secondary);
  font: 400 12px / 20px var(--fs-nav-font);
}

.header-utility {
  position: relative;
  display: flex;
}

.header-utility-trigger,
.header-utility-eye {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: 0;
  color: inherit;
  background: transparent;
  font: inherit;
  cursor: pointer;
}

.header-utility-trigger {
  min-width: 48px;
  height: calc(var(--fs-header-height) - 1px);
  padding-inline: 12px;
  white-space: nowrap;
  transition:
    color 300ms ease-in,
    background-color 300ms ease-in;

  &:hover,
  &[aria-expanded='true'] {
    color: var(--fs-nav-ink);
    background: var(--fs-nav-hover);
  }
}

.header-utility-links :where(button, a):focus-visible {
  outline: 2px solid var(--fs-nav-accent);
  outline-offset: -2px;
}

.header-utility-panel {
  z-index: 1;
  box-sizing: border-box;
  max-width: calc(100vw - 10px);
  max-height: max(0px, calc(100dvh - var(--utility-anchor-bottom) - 5px));
  overflow-y: auto;
  overscroll-behavior: contain;
  border: 1px solid var(--fs-nav-rule);
  background: var(--fs-nav-surface);
  box-shadow:
    0 8px 24px -4px rgb(0 0 0 / 10%),
    0 8px 12px -8px rgb(0 0 0 / 5%);
  white-space: normal;
  transform-origin: top left;
  animation: utility-open 150ms ease-out;
}

@keyframes utility-open {
  from {
    opacity: 0;
    transform: scale(0.97);
  }
  to {
    opacity: 1;
    transform: scale(1);
  }
}

.header-utility-panel--support {
  position: absolute;
  top: 100%;
  left: min(0px, calc(var(--utility-space-right) - 205px));
  width: 200px;
  padding: 8px;
}

.header-utility-panel--cost {
  position: fixed;
  top: var(--utility-anchor-bottom);
  right: 5px;
  width: 374px;
  padding: 12px;
  transform-origin: top right;
}

.header-utility-group {
  margin: 0;
  padding: 0;
  list-style: none;

  & + & {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid var(--fs-nav-rule);
  }
}

.header-utility-row {
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 32px;
  padding: 6px 8px;
  color: var(--fs-nav-secondary);
  transition:
    color 300ms ease-in,
    background-color 300ms ease-in;
  text-decoration: none;
  overflow-wrap: anywhere;

  &:hover,
  &:focus-visible {
    color: var(--fs-nav-ink);
    background: var(--fs-nav-hover);
  }

  svg {
    flex: 0 0 14px;
    font-size: 14px;
  }
}

.header-utility-balance {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin: 8px;
  padding: 12px 16px;
  background: #f2f5ff;
}

body[arco-theme='dark'] .header-utility-balance,
html[theme-color]:not([theme-color='#0052d9']) .header-utility-balance {
  background: var(--fs-nav-selected);
}

.header-utility-balance-detail {
  min-width: 0;
}

.header-utility-balance-value {
  display: flex;
  align-items: center;
  gap: 4px;

  strong {
    color: var(--fs-nav-ink);
    font-size: 20px;
    font-weight: 600;
    line-height: 28px;
    overflow-wrap: anywhere;
  }
}

.header-utility-eye {
  flex: 0 0 32px;
  height: 32px;
  font-size: 14px;

  &:hover {
    color: var(--fs-nav-accent);
  }
}

.header-utility-recharge {
  display: inline-flex;
  flex: 0 0 auto;
  align-items: center;
  min-height: 32px;
  padding-inline: 12px;
  color: var(--fs-nav-on-accent);
  background: var(--fs-nav-accent);
  text-decoration: none;

  &:hover {
    background: var(--fs-nav-accent-hover);
  }
  &:focus-visible {
    outline-offset: 2px;
  }
}

@media (width < 980px) {
  .header-utility-links {
    display: none;
  }
}

@media (pointer: coarse) {
  .header-utility-row,
  .header-utility-recharge {
    min-height: 44px;
  }
  .header-utility-eye {
    flex-basis: 44px;
    height: 44px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .header-utility-trigger,
  .header-utility-row {
    transition: none;
  }
  .header-utility-panel {
    animation: none;
  }
}
</style>
