<template>
  <div class="console-navigation" :class="{ 'is-open': visible }" :inert="!visible">
    <div class="console-navigation__mask" aria-hidden="true" @click="emit('close')" />
    <section
      id="console-global-navigation"
      ref="panel"
      class="console-navigation__panel"
      role="dialog"
      aria-modal="true"
      :aria-label="t('layout.navigation.title')"
      @keydown="trapFocus"
    >
      <aside class="console-navigation__rail">
        <button
          v-for="entry in rail"
          :key="entry.key"
          type="button"
          class="console-navigation__rail-item"
          :aria-pressed="view === entry.key"
          @click="view = entry.key"
        >
          <component :is="entry.icon" aria-hidden="true" />
          <span>{{ entry.label }}</span>
          <icon-right class="console-navigation__chevron" aria-hidden="true" />
        </button>
        <div class="console-navigation__favorites">
          <button
            type="button"
            class="console-navigation__favorites-title"
            :aria-pressed="view === 'favorites'"
            @click="view = 'favorites'"
          >
            <icon-star aria-hidden="true" />
            {{ t('layout.navigation.favorites') }}
          </button>
          <RouterLink
            v-for="item in favoriteItems"
            :key="item.path"
            :to="item.path"
            class="console-navigation__link"
            :aria-current="active === item.path ? 'page' : undefined"
            @click="followLink"
          >
            {{ label(item) }}
          </RouterLink>
          <p v-if="!favoriteItems.length">{{ t('layout.navigation.noFavorites') }}</p>
        </div>
      </aside>

      <div class="console-navigation__main">
        <div class="console-navigation__search">
          <a-input
            v-model="query"
            :placeholder="t('layout.navigation.search')"
            :input-attrs="{ 'aria-label': t('layout.navigation.search') }"
            allow-clear
            @press-enter="openOnlyResult"
          >
            <template #prefix><icon-search aria-hidden="true" /></template>
          </a-input>
        </div>

        <div ref="scroller" class="console-navigation__scroll">
          <section v-if="view === 'all' && !searchKey && recentItems.length" class="console-navigation__recent">
            <h2>{{ t('layout.navigation.recent') }}</h2>
            <div class="console-navigation__columns">
              <RouterLink
                v-for="item in recentItems.slice(0, 6)"
                :key="item.path"
                :to="item.path"
                class="console-navigation__link"
                :aria-current="active === item.path ? 'page' : undefined"
                @click="followLink"
              >
                {{ label(item) }}
              </RouterLink>
            </div>
          </section>

          <div v-if="shownGroups.length" class="console-navigation__columns">
            <section
              v-for="group in shownGroups"
              :key="group.path"
              :ref="(element) => setGroupRef(group.path, element)"
              class="console-navigation__group"
            >
              <h2>{{ group.title }}</h2>
              <div v-for="item in group.items" :key="item.path" class="console-navigation__row">
                <RouterLink
                  :to="item.path"
                  class="console-navigation__link"
                  :aria-current="active === item.path ? 'page' : undefined"
                  @click="followLink"
                >
                  {{ label(item) }}
                </RouterLink>
                <a-tooltip :content="favoriteLabel(item.path, label(item))" position="top">
                  <button
                    type="button"
                    class="console-navigation__star"
                    :aria-pressed="isFavorite(item.path)"
                    :aria-label="favoriteLabel(item.path, label(item))"
                    @click="onToggleFavorite(item.path)"
                  >
                    <icon-star-fill v-if="isFavorite(item.path)" aria-hidden="true" />
                    <icon-star v-else aria-hidden="true" />
                  </button>
                </a-tooltip>
              </div>
            </section>
          </div>
          <a-empty v-else :description="emptyText" />
        </div>
      </div>

      <nav class="console-navigation__index" :aria-label="t('layout.navigation.index')">
        <button
          type="button"
          class="console-navigation__close"
          :aria-label="t('layout.header.closeMenu')"
          @click="emit('close')"
        >
          <icon-close aria-hidden="true" />
        </button>
        <div v-if="view === 'all' && !searchKey" class="console-navigation__index-list">
          <button v-for="group in shownGroups" :key="group.path" type="button" @click="scrollToGroup(group.path)">
            {{ group.title }}
          </button>
        </div>
      </nav>
    </section>
  </div>
</template>
<script setup lang="ts">
import {
  IconApps,
  IconClose,
  IconDesktop,
  IconHistory,
  IconRight,
  IconSearch,
  IconStar,
  IconStarFill,
} from '@arco-design/web-vue/es/icon';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import { t } from '@/locales';
import { getActive } from '@/router';

import type { ConsoleNavigationView } from './menuRoutes';
import { useConsoleMenu } from './useConsoleMenu';

const props = defineProps<{ visible: boolean }>();
const emit = defineEmits<{ close: [] }>();
const view = defineModel<ConsoleNavigationView>('view', { required: true });
const route = useRoute();
const router = useRouter();
const {
  groups: allGroups,
  destinations,
  label,
  recent,
  recentItems,
  favoriteItems,
  isFavorite,
  favoriteLabel,
  toggleFavorite,
} = useConsoleMenu();
const panel = ref<HTMLElement>();
const scroller = ref<HTMLElement>();
const query = ref('');
const searchKey = computed(() => query.value.trim().toLocaleLowerCase());
const active = computed(() => getActive());
const sectionElements = new Map<string, HTMLElement>();

const rail = computed(
  () =>
    [
      { key: 'all', icon: IconApps, label: t('layout.navigation.all') },
      { key: 'resources', icon: IconDesktop, label: t('layout.navigation.resources') },
      { key: 'recent', icon: IconHistory, label: t('layout.navigation.recent') },
    ] as const,
);

const shownGroups = computed(() => {
  if (searchKey.value) {
    return allGroups.value.flatMap((group) => {
      const items = group.title.toLocaleLowerCase().includes(searchKey.value)
        ? group.items
        : group.items.filter((item) => `${label(item)} ${item.path}`.toLocaleLowerCase().includes(searchKey.value));
      return items.length ? [{ ...group, items }] : [];
    });
  }
  switch (view.value) {
    case 'resources':
      return allGroups.value.filter((group) => group.items.some((item) => item.path === '/client/services'));
    case 'recent':
      return recentItems.value.length
        ? [{ path: 'recent', title: t('layout.navigation.recent'), items: recentItems.value }]
        : [];
    case 'favorites':
      return favoriteItems.value.length
        ? [{ path: 'favorites', title: t('layout.navigation.favorites'), items: favoriteItems.value }]
        : [];
    default:
      return allGroups.value;
  }
});

const emptyText = computed(() => {
  if (searchKey.value) return t('layout.navigation.noResults');
  if (view.value === 'favorites') return t('layout.navigation.noFavorites');
  if (view.value === 'recent') return t('layout.navigation.noRecent');
  return t('shared.state.empty');
});

function onToggleFavorite(path: string) {
  const restoreFocus = isFavorite(path) && view.value === 'favorites' && !searchKey.value;
  toggleFavorite(path);
  if (restoreFocus) void nextTick(focusSearch);
}

function recordVisit() {
  if (!destinations.value.has(active.value)) return;
  const history = Array.isArray(recent.value) ? recent.value : [];
  recent.value = [active.value, ...history.filter((path) => path !== active.value)].slice(0, 12);
}

onMounted(recordVisit);
watch(() => route.path, recordVisit);
watch(view, () => {
  query.value = '';
  scroller.value?.scrollTo({ top: 0 });
});
watch(
  () => props.visible,
  async (open) => {
    if (!open) {
      query.value = '';
      return;
    }
    await nextTick();
    if (props.visible) focusSearch();
  },
);

function focusSearch() {
  panel.value?.querySelector('input')?.focus();
}

function setGroupRef(path: string, element: unknown) {
  if (element instanceof HTMLElement) sectionElements.set(path, element);
  else sectionElements.delete(path);
}

function scrollToGroup(path: string) {
  const element = sectionElements.get(path);
  const container = scroller.value;
  if (!element || !container) return;
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
  container.scrollTo({
    top: container.scrollTop + element.getBoundingClientRect().top - container.getBoundingClientRect().top - 12,
    behavior: motion,
  });
}

function followLink(event: MouseEvent) {
  if (event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey) emit('close');
}

function openOnlyResult() {
  const items = shownGroups.value.flatMap((group) => group.items);
  if (!searchKey.value || items.length !== 1) return;
  emit('close');
  void router.push(items[0].path);
}

function trapFocus(event: KeyboardEvent) {
  if (event.key !== 'Tab' || !panel.value) return;
  const controls = Array.from(
    panel.value.querySelectorAll<HTMLElement>('a[href], button:not([disabled]), input:not([disabled])'),
  ).filter((element) => element.tabIndex >= 0 && element.getClientRects().length);
  const first = controls[0];
  const last = controls.at(-1);
  if (event.shiftKey ? document.activeElement === first : document.activeElement === last) {
    event.preventDefault();
    (event.shiftKey ? last : first)?.focus();
  }
}
</script>
<style lang="less" scoped>
.console-navigation {
  position: fixed;
  inset: var(--fs-header-offset) 0 0;
  z-index: 1001;
  pointer-events: none;
  visibility: hidden;
  transition: visibility 0s linear 240ms;

  &.is-open {
    pointer-events: auto;
    visibility: visible;
    transition-delay: 0s;
  }
}

.console-navigation__mask {
  position: absolute;
  inset: 0;
  background: rgb(0 0 0 / 60%);
  opacity: 0;
  transition: opacity 200ms ease-out;
}

.console-navigation__panel {
  --nav-rail-width: 240px;
  --nav-index-width: 200px;
  position: relative;
  display: grid;
  grid-template-columns: var(--nav-rail-width) minmax(0, 1fr) var(--nav-index-width);
  grid-template-rows: minmax(0, 1fr);
  width: min(1233px, calc(100% - 20px));
  height: 100%;
  color: var(--fs-nav-ink);
  background: var(--fs-nav-surface);
  font: 400 14px / 22px var(--fs-nav-font);
  transform: translateX(-100%);
  transition: transform 240ms ease-out;
}

.is-open .console-navigation__mask {
  opacity: 1;
}
.is-open .console-navigation__panel {
  transform: translateX(0);
}

.console-navigation button,
.console-navigation__link {
  color: inherit;
  font: inherit;
  line-height: 22px;
  text-decoration: none;
  overflow-wrap: anywhere;

  &:focus-visible {
    outline: 2px solid var(--fs-nav-accent);
    outline-offset: -2px;
  }
}

.console-navigation__rail-item,
.console-navigation__favorites-title,
.console-navigation__index-list button,
.console-navigation__close,
.console-navigation__star {
  background: transparent;
  border: 0;
  cursor: pointer;
}

.console-navigation__rail,
.console-navigation__index {
  min-width: 0;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.console-navigation__rail {
  border-inline-end: 1px solid var(--fs-nav-rule);
}

.console-navigation .console-navigation__rail-item,
.console-navigation .console-navigation__favorites-title {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 45px;
  padding: 6px 16px;
  text-align: start;
  border-bottom: 1px solid var(--fs-nav-rule);
  transition:
    background-color 300ms ease-in,
    color 300ms ease-in;

  svg {
    flex: 0 0 16px;
    font-size: 16px;
  }
  span {
    min-width: 0;
  }
  .console-navigation__chevron {
    margin-inline-start: auto;
    color: var(--fs-nav-placeholder);
    font-size: 12px;
  }

  &:hover,
  &[aria-pressed='true'] {
    background: var(--fs-nav-hover);
  }
}

.console-navigation__favorites {
  padding: 12px 16px;

  .console-navigation__favorites-title {
    min-height: var(--fs-control-height);
    padding-inline: 0;
    border: 0;
    font-weight: 600;
  }

  p {
    margin: 8px 0 0;
    color: var(--fs-nav-placeholder);
    font-size: 12px;
    line-height: 20px;
  }
}

.console-navigation__main {
  display: grid;
  grid-template-rows: auto minmax(0, 1fr);
  min-width: 0;
  min-height: 0;
}

.console-navigation__search {
  padding: 12px 36px 0;

  :deep(.arco-input-wrapper) {
    height: 45px;
    padding-inline: 12px;
    background: var(--fs-nav-surface);
    color: var(--fs-nav-ink);
    border: 0;
    border-bottom: 1px solid var(--fs-nav-rule);
    border-radius: 0;
    box-shadow: none;
    transition: border-color 130ms ease-in;

    &:focus-within {
      border-bottom-color: var(--fs-nav-accent);
    }
  }

  :deep(.arco-input) {
    color: var(--fs-nav-ink);
    font: 400 14px / 22px var(--fs-nav-font);

    &::placeholder {
      color: var(--fs-nav-placeholder);
      opacity: 1;
    }
  }

  :deep(.arco-input-prefix) {
    color: var(--fs-nav-ink);
    font-size: 16px;
  }
}

.console-navigation__scroll {
  min-height: 0;
  padding: 16px 36px 32px;
  overflow: auto;
  overscroll-behavior: contain;
  scrollbar-gutter: stable;
}

.console-navigation__columns {
  display: grid;
  gap: 24px 32px;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  align-items: start;
}

.console-navigation__recent {
  margin-bottom: 34px;

  .console-navigation__columns {
    row-gap: 0;
  }
}

.console-navigation h2 {
  margin: 0 0 8px;
  color: var(--fs-nav-ink);
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
}

.console-navigation__group h2 {
  padding-bottom: 8px;
  border-bottom: 1px solid var(--fs-nav-rule);
  color: var(--fs-nav-accent);
}

.console-navigation__link {
  display: flex;
  align-items: center;
  min-width: 0;
  min-height: var(--fs-control-height);
  padding: 5px 4px;
  color: var(--fs-nav-secondary);

  &:hover {
    color: var(--fs-nav-hover-ink);
  }

  &[aria-current='page'] {
    color: var(--fs-nav-accent);
    background: var(--fs-nav-selected);
  }
}

.console-navigation__recent .console-navigation__link {
  background: transparent;
  color: var(--fs-nav-secondary);

  &:hover {
    color: var(--fs-nav-hover-ink);
    background: var(--fs-nav-hover);
  }
}

.console-navigation__row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) auto;

  &:hover,
  &:focus-within {
    background: var(--fs-nav-hover);
  }
}

.console-navigation .console-navigation__star {
  display: grid;
  width: var(--fs-control-height);
  place-items: center;
  color: var(--fs-nav-muted-icon);
  opacity: 0;
  transition:
    opacity 130ms ease-in,
    color 130ms ease-in;

  &[aria-pressed='true'] {
    color: rgb(var(--warning-6));
    opacity: 1;
  }
}

.console-navigation__row:hover .console-navigation__star,
.console-navigation__row:focus-within .console-navigation__star {
  opacity: 1;
}

.console-navigation__index {
  position: relative;
  padding-top: 45px;
  border-inline-start: 1px solid var(--fs-nav-rule);
}

.console-navigation .console-navigation__close {
  position: absolute;
  inset: 0 0 auto auto;
  z-index: 1;
  display: grid;
  width: 44px;
  height: 44px;
  place-items: center;
  font-size: 16px;

  &:hover {
    background: var(--fs-nav-hover);
  }
}

.console-navigation__index-list button {
  display: block;
  width: 100%;
  min-height: max(34px, var(--fs-control-height));
  padding: 6px 16px;
  color: var(--fs-nav-secondary);
  text-align: start;

  &:hover {
    color: var(--fs-nav-hover-ink);
    background: var(--fs-nav-hover);
  }
}

@media (pointer: coarse) {
  .console-navigation .console-navigation__star {
    opacity: 1;
  }
}

@media (width <= 1100px) {
  .console-navigation__columns {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    column-gap: 20px;
  }
  .console-navigation__scroll,
  .console-navigation__search {
    padding-inline: 20px;
  }
}

@media (width <= 1024px) {
  .console-navigation__panel {
    --nav-rail-width: 110px;
    --nav-index-width: 0px;
    width: 50%;
  }

  .console-navigation__index {
    position: static;
    border: 0;
    overflow: visible;
  }
  .console-navigation__index-list {
    display: none;
  }
  .console-navigation__search {
    padding: 6px 44px 0 12px;
  }
  .console-navigation__scroll {
    padding-inline: 12px;
    scrollbar-gutter: auto;
  }
  .console-navigation__columns {
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
  }
  .console-navigation .console-navigation__rail-item,
  .console-navigation .console-navigation__favorites-title {
    gap: 5px;
    padding-inline: 8px;
    font-size: 12px;
  }
  .console-navigation__favorites {
    padding: 8px;
  }
  .console-navigation__rail-item .console-navigation__chevron {
    display: none;
  }
}

@media (width <= 768px) {
  .console-navigation__panel {
    width: 100%;
  }
  .console-navigation__main :deep(.arco-input) {
    font-size: 16px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .console-navigation,
  .console-navigation__mask,
  .console-navigation__panel,
  .console-navigation__rail-item,
  .console-navigation .console-navigation__star {
    transition: none;
  }
}
</style>
