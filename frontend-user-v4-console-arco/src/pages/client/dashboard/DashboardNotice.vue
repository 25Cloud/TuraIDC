<template>
  <section
    v-if="!dismissed && currentNotice"
    class="dashboard-notice"
    :class="{ 'dashboard-notice--multiple': noticeCount > 1 }"
    :aria-label="t('client.dashboard.noticeTab')"
    @pointerenter="onPointerEnter"
    @pointerleave="hovered = false"
    @focusin="focused = true"
    @focusout="onFocusOut"
  >
    <icon-info-circle class="dashboard-notice__info" aria-hidden="true" />
    <div class="dashboard-notice__headline" :aria-live="canAutoplay ? 'off' : 'polite'" aria-atomic="true">
      <router-link
        class="dashboard-notice__title"
        :to="`/client/notices/${currentNotice.id}`"
        :title="currentNotice.title"
      >
        {{ currentNotice.title || t('client.dashboard.noticeTab') }}
      </router-link>
    </div>

    <div class="dashboard-notice__actions">
      <div v-if="noticeCount > 1" class="dashboard-notice__pagination">
        <button
          type="button"
          class="dashboard-notice__button"
          :aria-label="t('client.dashboard.previousNotice')"
          :title="t('client.dashboard.previousNotice')"
          @click="changeNotice(-1)"
        >
          <icon-left aria-hidden="true" />
        </button>
        <span class="dashboard-notice__page">{{ currentIndex + 1 }} / {{ noticeCount }}</span>
        <button
          type="button"
          class="dashboard-notice__button"
          :aria-label="t('client.dashboard.nextNotice')"
          :title="t('client.dashboard.nextNotice')"
          @click="changeNotice(1)"
        >
          <icon-right aria-hidden="true" />
        </button>
        <button
          v-if="!reducedMotion"
          type="button"
          class="dashboard-notice__button"
          :aria-label="playbackLabel"
          :title="playbackLabel"
          @click="paused = !paused"
        >
          <icon-play-circle-fill v-if="paused" aria-hidden="true" />
          <icon-pause-circle-fill v-else aria-hidden="true" />
        </button>
      </div>

      <router-link class="dashboard-notice__all" to="/client/notices">
        {{ t('layout.notice.viewAll') }}
      </router-link>
      <button
        type="button"
        class="dashboard-notice__button"
        :aria-label="t('client.dashboard.closeNotice')"
        :title="t('client.dashboard.closeNotice')"
        @click="dismissed = true"
      >
        <icon-close aria-hidden="true" />
      </button>
    </div>
  </section>
</template>
<script setup lang="ts">
import {
  IconClose,
  IconInfoCircle,
  IconLeft,
  IconPauseCircleFill,
  IconPlayCircleFill,
  IconRight,
} from '@arco-design/web-vue/es/icon';
import { computed, onActivated, onBeforeUnmount, onDeactivated, onMounted, ref, watch } from 'vue';

import { t } from '@/locales';
import type { ContentArticleRecord } from '@/types/client';

const props = defineProps<{ notices: ContentArticleRecord[] }>();

const rotationInterval = 5000;
const currentIndex = ref(0);
const dismissed = ref(false);
const paused = ref(false);
const hovered = ref(false);
const focused = ref(false);
const pageHidden = ref(true);
const reducedMotion = ref(false);
const active = ref(false);
let motionQuery: MediaQueryList | undefined;

const noticeCount = computed(() => props.notices.length);
const currentNotice = computed(() => props.notices[currentIndex.value]);
const playbackLabel = computed(() =>
  paused.value ? t('client.dashboard.playNotice') : t('client.dashboard.pauseNotice'),
);
const canAutoplay = computed(
  () =>
    active.value &&
    noticeCount.value > 1 &&
    !dismissed.value &&
    !paused.value &&
    !hovered.value &&
    !focused.value &&
    !pageHidden.value &&
    !reducedMotion.value,
);

function changeNotice(step: -1 | 1) {
  const count = noticeCount.value;
  if (count < 2) return;
  currentIndex.value = (currentIndex.value + step + count) % count;
}

function onPointerEnter(event: PointerEvent) {
  if (event.pointerType === 'mouse') hovered.value = true;
}

function onFocusOut(event: FocusEvent) {
  const root = event.currentTarget as HTMLElement;
  focused.value = event.relatedTarget instanceof Node && root.contains(event.relatedTarget);
}

function syncVisibility() {
  pageHidden.value = document.hidden;
}

function syncMotionPreference(event: MediaQueryListEvent) {
  reducedMotion.value = event.matches;
}

function startObserving() {
  if (active.value) return;
  syncVisibility();
  motionQuery = window.matchMedia('(prefers-reduced-motion: reduce)');
  reducedMotion.value = motionQuery.matches;
  motionQuery.addEventListener('change', syncMotionPreference);
  document.addEventListener('visibilitychange', syncVisibility);
  active.value = true;
}

function stopObserving() {
  active.value = false;
  motionQuery?.removeEventListener('change', syncMotionPreference);
  motionQuery = undefined;
  document.removeEventListener('visibilitychange', syncVisibility);
}

watch(noticeCount, (count) => {
  if (currentIndex.value >= count) currentIndex.value = 0;
  if (count === 0) {
    hovered.value = false;
    focused.value = false;
  }
});

watch(canAutoplay, (playing, _previous, onCleanup) => {
  if (!playing) return;
  const timer = window.setInterval(() => {
    if (canAutoplay.value && !document.hidden) changeNotice(1);
  }, rotationInterval);
  onCleanup(() => window.clearInterval(timer));
});

onMounted(startObserving);
onActivated(startObserving);
onDeactivated(() => {
  stopObserving();
  // 缓存页面再次进入时，关闭和暂停状态不延续到下一次访问。
  currentIndex.value = 0;
  dismissed.value = false;
  paused.value = false;
  hovered.value = false;
  focused.value = false;
});
onBeforeUnmount(stopObserving);
</script>
<style scoped>
.dashboard-notice {
  --notice-control-size: 32px;
  --notice-accent: var(--fs-nav-accent);

  display: grid;
  grid-template-columns: auto minmax(0, 1fr) auto;
  align-items: center;
  gap: 0 8px;
  box-sizing: border-box;
  min-width: 0;
  min-height: 40px;
  padding: 4px 16px;
  border-radius: 0;
  background: var(--fs-nav-surface);
  font-size: 12px;
  line-height: 20px;
}

.dashboard-notice__info {
  color: var(--notice-accent);
  font-size: 16px;
}

.dashboard-notice__title,
.dashboard-notice__all {
  color: var(--fs-nav-ink);
  text-decoration: none;
}

.dashboard-notice__title {
  display: block;
  overflow: hidden;
  padding-block: calc((var(--notice-control-size) - 20px) / 2);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.dashboard-notice__title:hover,
.dashboard-notice__all:hover {
  color: var(--notice-accent);
  text-decoration: underline;
}

.dashboard-notice__actions,
.dashboard-notice__pagination {
  display: flex;
  align-items: center;
}

.dashboard-notice__actions {
  justify-content: flex-end;
  gap: 0 4px;
}

.dashboard-notice__page {
  color: var(--color-text-2);
  font-variant-numeric: tabular-nums;
  white-space: nowrap;
}

.dashboard-notice__all,
.dashboard-notice__button {
  display: inline-grid;
  place-items: center;
  min-width: var(--notice-control-size);
  min-height: var(--notice-control-size);
}

.dashboard-notice__all {
  color: var(--notice-accent);
  text-align: center;
}

.dashboard-notice__button {
  width: var(--notice-control-size);
  padding: 0;
  border: 0;
  border-radius: 0;
  background: transparent;
  color: var(--color-text-2);
  font-size: 14px;
  cursor: pointer;
}

.dashboard-notice__button:hover {
  background: var(--color-fill-2);
  color: var(--notice-accent);
}

.dashboard-notice :focus-visible {
  outline: 2px solid var(--notice-accent);
  outline-offset: -2px;
}

@media (width <= 768px), (pointer: coarse) {
  .dashboard-notice {
    --notice-control-size: 44px;
  }
}

@media (width <= 600px) {
  .dashboard-notice--multiple {
    grid-template-columns: auto minmax(0, 1fr);
  }

  .dashboard-notice--multiple .dashboard-notice__actions {
    grid-column: 1 / -1;
    flex-wrap: wrap;
  }
}
</style>
