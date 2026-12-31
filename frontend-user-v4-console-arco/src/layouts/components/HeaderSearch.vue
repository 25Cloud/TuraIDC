<template>
  <div ref="root" class="header-search" @focusout="onFocusOut" @keydown.esc="onEscape">
    <button
      ref="trigger"
      type="button"
      class="header-navigation-search"
      :aria-label="t('layout.navigation.globalSearch')"
      :aria-expanded="open"
      aria-controls="header-search-panel"
      aria-keyshortcuts="/"
      @click="open = true"
    >
      <icon-search aria-hidden="true" />
      <span>{{ t('layout.navigation.globalSearch') }}</span>
      <kbd aria-hidden="true">/</kbd>
    </button>
    <Transition name="search-panel">
      <section
        v-if="open"
        id="header-search-panel"
        class="header-search__panel"
        role="search"
        :aria-label="t('layout.navigation.globalSearch')"
        @keydown="moveFocus"
      >
        <div class="header-search__field">
          <icon-search aria-hidden="true" />
          <input
            ref="input"
            v-model="query"
            type="text"
            autocomplete="off"
            spellcheck="false"
            maxlength="100"
            :aria-label="t('layout.navigation.globalSearch')"
            :placeholder="t('layout.navigation.globalSearch')"
            aria-controls="header-search-results"
            @keydown.enter="openFirst"
          />
          <button v-if="query" type="button" :aria-label="t('layout.notice.clear')" @click="clear">
            <icon-close-circle-fill aria-hidden="true" />
          </button>
          <button type="button" :aria-label="t('layout.navigation.closeSearch')" @click="closeAndFocus">
            <icon-close aria-hidden="true" />
          </button>
        </div>
        <div id="header-search-results" class="header-search__results">
          <section v-for="group in sections" :key="group.key" class="header-search__section">
            <h2>{{ group.title }}</h2>
            <div class="header-search__links" :class="{ 'is-instance': group.key === 'instances' }">
              <RouterLink
                v-for="item in group.items"
                :key="item.key"
                :to="item.to"
                :title="item.label"
                @click="onFollow"
              >
                <component :is="item.icon || IconApps" aria-hidden="true" />
                <span>{{ item.label }}</span>
              </RouterLink>
            </div>
          </section>
          <p v-if="searchState === 'loading'" role="status">{{ t('common.loading') }}</p>
          <p v-else-if="searchState === 'error'" role="alert">{{ t('client.dashboard.instanceSearchFailed') }}</p>
          <p v-else-if="!sections.length" role="status">{{ t('layout.navigation.noSearchResults') }}</p>
        </div>
      </section>
    </Transition>
  </div>
</template>
<script setup lang="ts">
import { IconApps, IconClose, IconCloseCircleFill, IconSearch } from '@arco-design/web-vue/es/icon';
import { onClickOutside } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { t } from '@/locales';
import type { MenuRoute } from '@/types/interface';

import { useConsoleMenu } from './useConsoleMenu';
import { useConsoleSearch } from './useConsoleSearch';

const open = defineModel<boolean>({ required: true });
const root = ref<HTMLElement>();
const input = ref<HTMLInputElement>();
const trigger = ref<HTMLButtonElement>();
const query = ref('');
const route = useRoute();
const router = useRouter();
const { label, destinations, favoriteItems, recentItems } = useConsoleMenu();
const { menuMatches, instanceMatches, searchState } = useConsoleSearch(query, open);

function links(items: MenuRoute[]) {
  return items.map((item) => ({ key: String(item.path), to: String(item.path), label: label(item), icon: item.icon }));
}

const sections = computed(() => {
  if (query.value.trim()) {
    return [
      { key: 'features', title: t('layout.navigation.all'), items: menuMatches.value },
      { key: 'instances', title: t('client.dashboard.quickMyServices'), items: instanceMatches.value },
    ].filter((section) => section.items.length);
  }

  const favorites = favoriteItems.value.slice(0, 6);
  const used = new Set(favorites.map((item) => item.path));
  const recent = recentItems.value.filter((item) => item.path !== route.path && !used.has(item.path)).slice(0, 4);
  recent.forEach((item) => used.add(item.path));
  const frequent = [
    '/client/services',
    '/client/invoices',
    '/client/tickets',
    '/client/recharge',
    '/client/orders',
    '/client/help',
    '/client/payments',
    '/client/coupons',
  ].flatMap((path) => {
    const item = destinations.value.get(path);
    return item && !used.has(path) ? [item] : [];
  });
  return [
    { key: 'favorites', title: t('layout.navigation.favorites'), items: links(favorites) },
    { key: 'recent', title: t('layout.navigation.recent'), items: links(recent) },
    { key: 'frequent', title: t('client.dashboard.frequentTitle'), items: links(frequent) },
  ].filter((section) => section.items.length);
});

watch(open, async (visible) => {
  if (!visible) {
    query.value = '';
    return;
  }
  await nextTick();
  if (open.value) input.value?.focus();
});
watch(
  () => route.fullPath,
  () => {
    open.value = false;
  },
);
onClickOutside(root, () => {
  open.value = false;
});

function onFocusOut(event: FocusEvent) {
  if (event.relatedTarget instanceof Node && !root.value?.contains(event.relatedTarget)) open.value = false;
}

function clear() {
  query.value = '';
  input.value?.focus();
}

function closeAndFocus() {
  open.value = false;
  trigger.value?.focus();
}

function onEscape(event: KeyboardEvent) {
  if (!open.value || event.isComposing) return;
  event.stopPropagation();
  event.preventDefault();
  closeAndFocus();
}

function onFollow(event: MouseEvent) {
  if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) open.value = false;
}

function openFirst(event: KeyboardEvent) {
  if (event.isComposing || !query.value.trim()) return;
  const first = sections.value[0]?.items[0];
  if (!first) return;
  open.value = false;
  void router.push(first.to);
}

// 方向键直接聚焦可访问的真实链接，保留 Tab、回车和浏览器在新标签中打开的行为。
function moveFocus(event: KeyboardEvent) {
  if (event.isComposing || !input.value || !root.value || !['ArrowDown', 'ArrowUp'].includes(event.key)) return;
  const controls = [input.value, ...Array.from(root.value.querySelectorAll<HTMLAnchorElement>('a[href]'))];
  const index = controls.findIndex((element) => element === event.target);
  if (index < 0 || controls.length === 1) return;
  event.preventDefault();
  const step = event.key === 'ArrowDown' ? 1 : -1;
  controls[(index + step + controls.length) % controls.length].focus();
}
</script>
<style scoped lang="less">
.header-search {
  position: relative;
  flex: 0 1 400px;
  min-width: 44px;
  margin-inline-end: 16px;
  display: flex;
  align-items: center;
  align-self: stretch;

  button,
  input {
    padding: 0;
    border: 0;
    color: inherit;
    background: transparent;
    font: inherit;
  }

  button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
  }

  :is(button, a):focus-visible {
    outline: 2px solid var(--fs-nav-accent);
    outline-offset: -2px;
  }

  svg {
    flex: none;
    font-size: 16px;
  }
  span {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
}

.header-search .header-navigation-search {
  gap: 12px;
  justify-content: flex-start;
  width: 100%;
  height: 34px;
  padding-inline: 12px;
  border: 1px solid var(--fs-nav-header-rule);
  background: var(--fs-nav-surface);
  color: var(--fs-nav-placeholder);
  transition: border-color 200ms ease-in-out;

  &:hover {
    border-color: var(--fs-nav-accent);
  }
  svg {
    color: var(--fs-nav-accent);
  }
  kbd {
    margin-inline-start: auto;
    padding: 0 5px;
    border: 1px solid var(--fs-nav-rule);
    border-radius: 4px;
    font: inherit;
  }
}

.header-search__panel {
  position: absolute;
  z-index: 2;
  top: 0;
  left: 50%;
  transform: translateX(-50%);
  display: flex;
  flex-direction: column;
  width: min(642px, 100vw);
  max-height: min(620px, 90dvh);
  box-sizing: border-box;
  border: 1px solid var(--fs-nav-rule);
  border-top: 0;
  color: var(--fs-nav-ink);
  background: var(--fs-nav-surface) url('../../assets/header-search.png') no-repeat right top / 516px auto;
  box-shadow:
    0 4px 40px rgb(0 0 0 / 5%),
    0 8px 64px rgb(0 0 0 / 5%);
}

.header-search__field {
  display: flex;
  align-items: center;
  flex: none;
  padding: 0 8px 0 24px;
  border-bottom: 1px solid var(--fs-nav-rule);

  input {
    flex: 1;
    min-width: 0;
    height: 48px;
    padding: 0 8px;
    font: 400 14px / 48px var(--fs-nav-font);
    outline: none;
    &::placeholder {
      color: var(--fs-nav-placeholder);
    }
  }

  button {
    width: 32px;
    height: 32px;
    color: var(--fs-nav-secondary);
    &:hover {
      color: var(--fs-nav-accent);
    }
  }
}

.header-search__results {
  min-height: 0;
  padding: 8px 24px 24px;
  overflow-y: auto;
  overscroll-behavior: contain;

  p {
    margin: 16px 0;
    text-align: center;
    color: var(--fs-nav-secondary);
  }
  h2 {
    margin: 0 0 8px;
    color: var(--fs-nav-placeholder);
    font: 400 12px / 24px var(--fs-nav-font);
  }
}

.header-search__section + .header-search__section {
  margin-top: 16px;
}

.header-search__links {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;

  &.is-instance {
    grid-template-columns: minmax(0, 1fr);
  }

  a {
    display: flex;
    align-items: center;
    min-height: 40px;
    gap: 12px;
    padding: 0 12px;
    background: var(--fs-nav-surface);
    color: var(--fs-nav-ink);
    border: 1px solid var(--fs-nav-rule);
    text-decoration: none;
    transition:
      color 150ms ease,
      border-color 150ms ease;

    &:hover,
    &:focus-visible {
      color: var(--fs-nav-accent);
      border-color: var(--fs-nav-accent);
    }
  }
}

.search-panel-enter-active,
.search-panel-leave-active {
  transform-origin: top;
  transition:
    opacity 150ms ease-in-out,
    transform 200ms ease-in-out;
}

.search-panel-enter-from,
.search-panel-leave-to {
  opacity: 0;
  transform: translateX(-50%) scaleY(0.97);
  pointer-events: none;
}

body[arco-theme='dark'] .header-search__panel {
  background-image: none;
}

@media (width < 1100px) {
  .header-search {
    position: static;
  }
}

@media (width < 768px) {
  .header-search {
    flex: 0 0 44px;
    margin: 0;

    .header-navigation-search {
      height: 44px;
      justify-content: center;
      border: 0;
      padding: 0;

      span,
      kbd {
        display: none;
      }
    }
  }

  .header-search__panel {
    max-height: 100dvh;
    border-inline: none;
  }
  .header-search__field {
    padding-inline: 12px 0;
    input {
      font-size: 16px;
    }
    button {
      width: 44px;
      height: 44px;
    }
  }

  .header-search__results {
    padding: 8px 12px 12px;
  }
  .header-search__links a {
    min-height: 44px;
    gap: 8px;
    padding: 0 8px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .header-search .header-navigation-search,
  .header-search__links a,
  .search-panel-enter-active,
  .search-panel-leave-active {
    transition: none;
  }
}
</style>
