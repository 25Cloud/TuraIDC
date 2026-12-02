<template>
  <section ref="heroSectionRef" class="hero-section">
    <div class="hero-bg" aria-hidden="true">
      <div class="hero-bg__image-wrap">
        <Transition :name="bgSlideName">
          <img
            v-if="activeImage"
            :key="activeImage"
            class="hero-bg__image"
            :src="resolvedImageSrc(activeImage)"
            alt=""
            decoding="async"
          />
        </Transition>
      </div>
      <div class="hero-bg__video-wrap">
        <video
          v-if="heroVideoEnabled"
          ref="videoARef"
          class="hero-bg__video"
          :class="{
            'hero-bg__video--active': activeVideoSlot === 'a' && videoReady,
            'hero-bg__video--instant': instantVideoReveal,
          }"
          :src="resolvedVideoSrc(videoSlotA)"
          :poster="resolvedVideoSrc(activePoster)"
          autoplay
          muted
          loop
          playsinline
          :preload="videoSlotA && activeVideoSlot === 'a' ? 'auto' : 'none'"
          @loadeddata="onVideoALoadedData"
          @canplay="onVideoACanPlay"
          @loadedmetadata="onVideoMetadata($event, 'a')"
          @playing="onVideoPlaying('a')"
          @pause="onVideoPaused('a')"
        ></video>
        <video
          v-if="heroVideoEnabled"
          ref="videoBRef"
          class="hero-bg__video"
          :class="{
            'hero-bg__video--active': activeVideoSlot === 'b' && videoReady,
            'hero-bg__video--instant': instantVideoReveal,
          }"
          :src="resolvedVideoSrc(videoSlotB)"
          :poster="resolvedVideoSrc(activePoster)"
          autoplay
          muted
          loop
          playsinline
          :preload="videoSlotB && activeVideoSlot === 'b' ? 'auto' : 'none'"
          @loadeddata="onVideoBLoadedData"
          @canplay="onVideoBCanPlay"
          @loadedmetadata="onVideoMetadata($event, 'b')"
          @playing="onVideoPlaying('b')"
          @pause="onVideoPaused('b')"
        ></video>
      </div>
      <div
        class="hero-bg__scrim"
        :class="{ 'hero-bg__scrim--frosted': Boolean(activeImage) }"
      ></div>
    </div>

    <div
      class="container hero-stage"
      @mouseenter="pauseRotation"
      @mouseleave="resumeRotation"
      @touchstart="handleTouchStart"
      @touchend="handleTouchEnd"
      @touchcancel="handleTouchCancel"
    >
      <!-- aside 不允许覆盖为 tablist（axe aria-allowed-role）：换 div 保留 role -->
      <div
        class="hero-rail"
        role="tablist"
        :aria-label="$t('home.hero.productEntries')"
      >
        <button
          v-for="(slide, index) in heroSlides"
          :key="slide.key"
          type="button"
          role="tab"
          class="hero-rail__item"
          :class="{ 'is-active': index === activeIndex }"
          :aria-selected="index === activeIndex"
          @click="activateSlide(index)"
        >
          <span
            v-if="slide.ribbon"
            class="hero-rail__ribbon"
            :class="`hero-rail__ribbon--${slide.ribbonType}`"
          >
            {{ slide.ribbon }}
          </span>
          <span class="hero-rail__label">{{ slide.railTitle }}</span>
          <el-icon class="hero-rail__arrow"><ArrowRight /></el-icon>
        </button>
      </div>

      <div ref="bodyRef" class="hero-body">
        <Transition :name="bodySlideName">
          <div :key="activeSlide.key" class="hero-body__panel">
            <h1 class="hero-title">{{ activeSlide.title }}</h1>
            <p class="hero-desc">{{ activeSlide.desc }}</p>
            <div class="hero-actions">
              <button
                type="button"
                class="hero-cta hero-cta--primary"
                @click="router.push(activeSlide.primaryPath)"
              >
                {{ activeSlide.primaryText }}
              </button>
              <button
                type="button"
                class="hero-cta hero-cta--secondary"
                @click="router.push(activeSlide.secondaryPath)"
              >
                {{ activeSlide.secondaryText }}
              </button>
            </div>
          </div>
        </Transition>
        <!--
          离屏测量层：把所有 slide 的面板各渲染一份（不可见、不占布局），
          量出最高的一块，锁进 .hero-body 的 min-height。
          标题用 span 而非 h1：这里只是测量副本，不应产生 N 个额外 H1。
          见 reserveTallestPanel()。
        -->
        <div class="hero-body__measure" aria-hidden="true">
          <div
            v-for="slide in heroSlides"
            :key="`measure-${slide.key}`"
            class="hero-body__panel"
          >
            <span class="hero-title">{{ slide.title }}</span>
            <p class="hero-desc">{{ slide.desc }}</p>
            <div class="hero-actions">
              <span class="hero-cta hero-cta--primary">{{
                slide.primaryText
              }}</span>
              <span class="hero-cta hero-cta--secondary">{{
                slide.secondaryText
              }}</span>
            </div>
          </div>
        </div>
      </div>

      <div
        class="hero-dots"
        role="tablist"
        :aria-label="$t('home.hero.carouselIndicator')"
      >
        <button
          v-for="(slide, index) in heroSlides"
          :key="`dot-${slide.key}`"
          type="button"
          role="tab"
          class="hero-dots__item"
          :class="{ 'is-active': index === activeIndex }"
          :aria-label="$t('home.hero.switchTo', { title: slide.railTitle })"
          :aria-selected="index === activeIndex"
          @click="activateSlide(index)"
        ></button>
      </div>

      <div
        class="hero-mobile-nav"
        role="group"
        :aria-label="$t('home.hero.carouselControls')"
      >
        <div class="hero-mobile-nav__dots">
          <button
            v-for="(slide, index) in heroSlides"
            :key="`m-dot-${slide.key}`"
            type="button"
            class="hero-mobile-nav__dot"
            :class="{ 'is-active': index === activeIndex }"
            :aria-label="$t('home.hero.switchTo', { title: slide.railTitle })"
            :aria-current="index === activeIndex ? 'true' : undefined"
            @click="activateSlide(index)"
          ></button>
        </div>
      </div>
    </div>

    <div class="container">
      <div class="hero-feature-strip">
        <article
          v-for="feature in heroFeatures"
          :key="feature.key"
          class="hero-feature"
          @click="feature.path && router.push(feature.path)"
        >
          <span class="hero-feature__kicker">{{ feature.kicker }}</span>
          <strong class="hero-feature__title">{{ feature.title }}</strong>
          <p class="hero-feature__desc">{{ feature.desc }}</p>
        </article>
      </div>
    </div>
  </section>
</template>

<script setup>
import {
  computed,
  nextTick,
  onBeforeUnmount,
  onMounted,
  ref,
  shallowRef,
  watch,
} from "vue";
import { useRouter } from "vue-router";
import { ElIcon } from "element-plus/es/components/icon/index.mjs";
import { ArrowRight } from "@element-plus/icons-vue";
import { t } from "@/locales";
import { resolveApiAssetUrl } from "@/utils/apiAssetUrl";

const props = defineProps({
  hero: {
    type: Object,
    default: () => ({}),
  },
});

const router = useRouter();
const heroSectionRef = ref(null);
const apiBaseUrl = String(import.meta.env.VITE_API_BASE_URL || "");
const videoARef = ref(null);
const videoBRef = ref(null);
const videoReady = ref(false);
// 首次显示视频时跳过 0.8s 淡入，避免 LCP 首帧再叠加过渡延迟
const instantVideoReveal = ref(true);
const heroVideoEnabled = ref(false);
const activeVideoSlot = ref("a");
const videoSlotA = ref("");
const videoSlotB = ref("");
const videoDurations = new Map();
const activeIndex = ref(0);
// 轮播水平切换方向：>=0 表示切换到后一张（内容向左滑出），<0 表示前一张
const slideDirection = ref(1);
const heroSlides = shallowRef(Object.freeze([]));
const heroFeatures = shallowRef(Object.freeze([]));

function resolvedVideoSrc(url) {
  return resolveApiAssetUrl(url, apiBaseUrl);
}

function resolvedImageSrc(url) {
  return resolveApiAssetUrl(url, apiBaseUrl);
}

// 与管理端 HomeHeroService::defaultSlides() 保持一致，后端不可用时仍保留兜底
function freezeConfigList(list) {
  return Object.freeze(list.map((item) => Object.freeze({ ...item })));
}

function freezeNormalizedList(list, normalizer) {
  return Object.freeze(
    list.map((item, index) => Object.freeze(normalizer(item, index))),
  );
}

const DEFAULT_SLIDES = freezeConfigList([
  {
    key: "refresh",
    railTitle: t("home.hero.slides.refresh.railTitle"),
    title: t("home.hero.slides.refresh.title"),
    desc: t("home.hero.entry"),
    primaryText: t("home.hero.slides.refresh.primaryText"),
    primaryPath: "/products",
    secondaryText: t("home.hero.slides.refresh.secondaryText"),
    secondaryPath: "/about",
    shape: "computer",
    video: "",
    image: "",
    ribbon: "",
    ribbonType: "new",
  },
  {
    key: "global",
    railTitle: t("home.hero.slides.global.railTitle"),
    title: t("home.hero.slides.global.title"),
    desc: t("home.hero.global"),
    primaryText: t("home.hero.slides.global.primaryText"),
    primaryPath: "/products",
    secondaryText: t("home.hero.slides.global.secondaryText"),
    secondaryPath: "/help",
    shape: "connection",
    video: "",
    image: "",
    ribbon: "",
    ribbonType: "new",
  },
  {
    key: "security",
    railTitle: t("home.hero.slides.security.railTitle"),
    title: t("home.hero.slides.security.title"),
    desc: t("home.hero.tier"),
    primaryText: t("home.hero.slides.security.primaryText"),
    primaryPath: "/products",
    secondaryText: t("home.hero.slides.security.secondaryText"),
    secondaryPath: "/help",
    shape: "security",
    video: "",
    image: "",
    ribbon: "",
    ribbonType: "new",
  },
  {
    key: "value",
    railTitle: t("home.hero.slides.value.railTitle"),
    title: t("home.hero.slides.value.title"),
    desc: t("home.hero.firstOrder"),
    primaryText: t("home.hero.slides.value.primaryText"),
    primaryPath: "/products",
    secondaryText: t("home.hero.slides.value.secondaryText"),
    secondaryPath: "/products",
    shape: "value",
    video: "",
    image: "",
    ribbon: "",
    ribbonType: "warm",
  },
  {
    key: "support",
    railTitle: t("home.hero.slides.support.railTitle"),
    title: t("home.hero.slides.support.title"),
    desc: t("home.hero.support"),
    primaryText: t("home.hero.slides.support.primaryText"),
    primaryPath: "/help",
    secondaryText: t("home.hero.slides.support.secondaryText"),
    secondaryPath: "/about",
    shape: "support",
    video: "",
    image: "",
    ribbon: "",
    ribbonType: "new",
  },
]);

const DEFAULT_FEATURES = freezeConfigList([
  {
    key: "dynamic",
    kicker: t("home.hero.features.dynamic.kicker"),
    title: t("home.hero.features.dynamic.title"),
    desc: t("home.hero.cn2"),
    path: "/products",
  },
  {
    key: "activity",
    kicker: t("home.hero.features.activity.kicker"),
    title: t("home.hero.features.activity.title"),
    desc: t("home.hero.cloud2c2g"),
    path: "/notices",
  },
  {
    key: "enterprise",
    kicker: t("home.hero.features.enterprise.kicker"),
    title: t("home.hero.features.enterprise.title"),
    desc: t("home.hero.billing"),
    path: "/about",
  },
  {
    key: "cloud-desktop",
    kicker: t("home.hero.features.cloudDesktop.kicker"),
    title: t("home.hero.features.cloudDesktop.title"),
    desc: t("home.hero.xian"),
    path: "/products",
  },
  {
    key: "new",
    kicker: t("home.hero.features.new.kicker"),
    title: t("home.hero.features.new.title"),
    desc: t("home.hero.ddos"),
    path: "/products",
  },
]);

const ALLOWED_SHAPES = new Set([
  "computer",
  "connection",
  "security",
  "value",
  "support",
]);
const ALLOWED_RIBBON_TYPES = new Set(["hot", "warm", "new"]);

function pickString(value, fallback = "") {
  if (value === undefined || value === null) return fallback;
  const text = String(value);
  return text.trim() === "" ? fallback : text;
}

function normalizeSlide(raw, index = 0) {
  const source = raw && typeof raw === "object" ? raw : {};
  const shape = pickString(source.shape, "computer");
  const ribbonType = pickString(source.ribbon_type ?? source.ribbonType, "new");

  return {
    key: pickString(source.key, `slide-${index}`),
    railTitle: pickString(
      source.rail_title ?? source.railTitle,
      t("home.hero.unnamed"),
    ),
    title: pickString(source.title, ""),
    desc: pickString(source.desc, ""),
    primaryText: pickString(
      source.primary_text ?? source.primaryText,
      t("home.hero.learnMore"),
    ),
    primaryPath: pickString(
      source.primary_path ?? source.primaryPath,
      "/products",
    ),
    secondaryText: pickString(
      source.secondary_text ?? source.secondaryText,
      t("home.hero.viewDetail"),
    ),
    secondaryPath: pickString(
      source.secondary_path ?? source.secondaryPath,
      "/about",
    ),
    shape: ALLOWED_SHAPES.has(shape) ? shape : "computer",
    video: pickString(source.video, ""),
    // 轮播背景图。与视频并存时视频铺在上层，图片充当封面与移动端/弱网兜底。
    image: pickString(source.image, ""),
    // 视频首帧静态封面：管理端可配置，前端据此为 <video> 补 poster，
    // 使 LCP 锚定在快速绘制的占位图上，而非等视频下载+解码。
    poster: pickString(
      source.video_poster ?? source.videoPoster ?? source.poster,
      "",
    ),
    ribbon: pickString(source.ribbon, ""),
    ribbonType: ALLOWED_RIBBON_TYPES.has(ribbonType) ? ribbonType : "new",
  };
}

function normalizeFeature(raw, index = 0) {
  const source = raw && typeof raw === "object" ? raw : {};
  return {
    key: pickString(source.key, `feature-${index}`),
    kicker: pickString(source.kicker, ""),
    title: pickString(source.title, ""),
    desc: pickString(source.desc, ""),
    path: pickString(source.path, ""),
  };
}

const EMPTY_SLIDES = Object.freeze([]);
const EMPTY_FEATURES = Object.freeze([]);
const EMPTY_HERO = Object.freeze({
  slides: EMPTY_SLIDES,
  features: EMPTY_FEATURES,
});

const hero = computed(() =>
  props.hero && typeof props.hero === "object" ? props.hero : EMPTY_HERO,
);

function hasHeroField(data, key) {
  return Boolean(
    data &&
    typeof data === "object" &&
    Object.prototype.hasOwnProperty.call(data, key),
  );
}

function normalizeHeroSlides(data) {
  const slides = Array.isArray(data?.slides) ? data.slides : [];
  if (hasHeroField(data, "slides")) {
    return freezeNormalizedList(slides, normalizeSlide);
  }

  return freezeNormalizedList(DEFAULT_SLIDES, normalizeSlide);
}

function normalizeHeroFeatures(data) {
  const features = Array.isArray(data?.features) ? data.features : [];
  if (hasHeroField(data, "features")) {
    return freezeNormalizedList(features, normalizeFeature);
  }

  return freezeNormalizedList(DEFAULT_FEATURES, normalizeFeature);
}

// hero 是 computed，父组件传入新 hero 对象时引用即变化，无需 deep 遍历
watch(
  hero,
  (value) => {
    const nextSlides = normalizeHeroSlides(value);
    const nextFeatures = normalizeHeroFeatures(value);

    heroSlides.value = nextSlides;
    heroFeatures.value = nextFeatures;

    if (activeIndex.value >= nextSlides.length) {
      activeIndex.value = 0;
    }

    // 字体就位后量高度，否则会量到 fallback 字形的尺寸
    nextTick(reserveTallestPanel);
  },
  { immediate: true },
);

const activeSlide = computed(
  () =>
    heroSlides.value[activeIndex.value] ||
    heroSlides.value[0] ||
    DEFAULT_SLIDES[0],
);

// 当前 slide 的视频首帧封面：为空时不设 poster，由 video 默认行为兜底
const activePoster = computed(() => String(activeSlide.value?.poster || ""));

// 当前 slide 的背景图：为空时不渲染图片层，遮罩退回原来的视频渐变样式
const activeImage = computed(() => String(activeSlide.value?.image || ""));

// 轮播切换方向：决定正文面板与背景图是「向左」还是「向右」滑动。
// 环形轮播下取最短方向，避免 0 → 最后一张时整圈回退。
watch(activeIndex, (next, prev) => {
  if (prev === undefined || next === prev) return;
  const count = heroSlides.value.length || 1;
  const forward = (next - prev + count) % count;
  slideDirection.value = forward === 0 ? 1 : forward <= count / 2 ? 1 : -1;
});

const bodySlideName = computed(() =>
  slideDirection.value >= 0 ? "hero-h-next" : "hero-h-prev",
);
const bgSlideName = computed(() =>
  slideDirection.value >= 0 ? "hero-bg-h-next" : "hero-bg-h-prev",
);

/*
 * 锁定 .hero-body 的高度，避免切换时整块内容上下跳。
 *
 * 之前切出面板是 position:absolute，容器高度只由切入面板决定：
 * 遇到更长的文案，切入瞬间容器变高 → .hero-stage 是 align-items:center，
 * 正文块会整体上移几十像素，视觉上就是「抽一下」。
 *
 * 这里把每张 slide 的面板都渲染到离屏测量层，取最高的一块写进 min-height，
 * 容器高度在整个轮播周期内保持恒定，切换只发生水平位移。
 */
const bodyRef = ref(null);
const bodyMinHeight = ref("");
let measureRafId = 0;

function reserveTallestPanel() {
  if (typeof window === "undefined") return;
  if (measureRafId) {
    window.cancelAnimationFrame(measureRafId);
  }
  measureRafId = window.requestAnimationFrame(() => {
    measureRafId = 0;
    const host = bodyRef.value;
    if (!host) return;
    const panels = host.querySelectorAll(".hero-body__measure > *");
    let tallest = 0;
    panels.forEach((el) => {
      const h = el.getBoundingClientRect().height;
      if (h > tallest) tallest = h;
    });
    bodyMinHeight.value = tallest > 0 ? `${Math.ceil(tallest)}px` : "";
  });
}

function watchBodyWidth() {
  if (typeof window === "undefined") return;
  const host = bodyRef.value;
  if (!host || typeof ResizeObserver === "undefined") return;
  const observer = new ResizeObserver(() => {
    reserveTallestPanel();
  });
  observer.observe(host);
  return observer;
}

let bodyResizeObserver = null;

const MIN_ROTATION_INTERVAL = 6000;
const MAX_ROTATION_INTERVAL = 15000;
const PLAYBACK_RETRY_DELAY = 400;
const MAX_PLAYBACK_RETRIES = 3;
const HERO_VIDEO_IDLE_TIMEOUT = 1200;
const HERO_VIDEO_MOBILE_WIDTH = 768;
const SLOW_CONNECTION_TYPES = new Set(["slow-2g", "2g", "3g"]);
const SWIPE_THRESHOLD = 50;
let rotationTimer = null;
let heroVisibilityObserver = null;
let playbackRetryTimer = null;
let videoEnableTimer = null;
let videoEnableIdleId = null;
let playbackRetryCount = 0;
let isUnmounting = false;
let isHovering = false;
let touchStartX = 0;

function getNavigatorConnection() {
  if (typeof navigator === "undefined") return null;
  return (
    navigator.connection ||
    navigator.mozConnection ||
    navigator.webkitConnection ||
    null
  );
}

function clearVideoSlots() {
  videoSlotA.value = "";
  videoSlotB.value = "";
  activeVideoSlot.value = "a";
  videoReady.value = false;
}

function shouldEnableHeroVideo() {
  if (typeof window === "undefined") return false;
  if (
    window.matchMedia?.(`(max-width: ${HERO_VIDEO_MOBILE_WIDTH}px)`).matches
  ) {
    return false;
  }
  if (window.matchMedia?.("(prefers-reduced-motion: reduce)").matches) {
    return false;
  }

  const connection = getNavigatorConnection();
  if (connection?.saveData) {
    return false;
  }

  return !SLOW_CONNECTION_TYPES.has(connection?.effectiveType);
}

function clearVideoEnableSchedule() {
  if (videoEnableTimer) {
    window.clearTimeout(videoEnableTimer);
    videoEnableTimer = null;
  }

  if (
    videoEnableIdleId !== null &&
    typeof window !== "undefined" &&
    typeof window.cancelIdleCallback === "function"
  ) {
    window.cancelIdleCallback(videoEnableIdleId);
    videoEnableIdleId = null;
  }
}

function disableHeroVideo() {
  clearVideoEnableSchedule();
  heroVideoEnabled.value = false;
  resetPlaybackRetry();
  stopPlaybackRetry();
  pauseAllVideos();
  clearVideoSlots();
}

function enableHeroVideo() {
  if (!shouldEnableHeroVideo()) {
    disableHeroVideo();
    return;
  }

  heroVideoEnabled.value = true;
  switchToSlide(activeIndex.value);
}

function scheduleHeroVideoEnable() {
  if (!shouldEnableHeroVideo()) {
    disableHeroVideo();
    return;
  }

  clearVideoEnableSchedule();

  const activate = () => {
    videoEnableTimer = null;
    videoEnableIdleId = null;
    if (!isUnmounting) {
      enableHeroVideo();
    }
  };

  if (
    typeof window !== "undefined" &&
    typeof window.requestIdleCallback === "function"
  ) {
    videoEnableIdleId = window.requestIdleCallback(activate, {
      timeout: HERO_VIDEO_IDLE_TIMEOUT,
    });
    return;
  }

  videoEnableTimer = window.setTimeout(activate, HERO_VIDEO_IDLE_TIMEOUT);
}

function getRotationInterval() {
  const src = activeSlide.value.video;
  if (!src) return MIN_ROTATION_INTERVAL;
  const duration = videoDurations.get(src);
  if (duration && duration > 0) {
    return Math.min(
      MAX_ROTATION_INTERVAL,
      Math.max(MIN_ROTATION_INTERVAL, duration * 1000),
    );
  }
  return MIN_ROTATION_INTERVAL;
}

function stopRotation() {
  if (rotationTimer) {
    clearTimeout(rotationTimer);
    rotationTimer = null;
  }
}

function stopPlaybackRetry() {
  if (playbackRetryTimer) {
    clearTimeout(playbackRetryTimer);
    playbackRetryTimer = null;
  }
}

function resetPlaybackRetry() {
  playbackRetryCount = 0;
  stopPlaybackRetry();
}

function isDocumentVisible() {
  return (
    typeof document === "undefined" || document.visibilityState !== "hidden"
  );
}

function getVideoElement(slot = activeVideoSlot.value) {
  return slot === "a" ? videoARef.value : videoBRef.value;
}

function prepareVideoElement(videoEl) {
  if (!videoEl) return;
  videoEl.muted = true;
  videoEl.loop = true;
  videoEl.playsInline = true;
  videoEl.setAttribute("playsinline", "");
}

function pauseVideo(videoEl) {
  if (videoEl && !videoEl.paused) {
    videoEl.pause();
  }
}

function pauseInactiveVideo() {
  const inactiveSlot = activeVideoSlot.value === "a" ? "b" : "a";
  pauseVideo(getVideoElement(inactiveSlot));
}

function pauseAllVideos() {
  pauseVideo(videoARef.value);
  pauseVideo(videoBRef.value);
}

function ensureActiveVideoPlayback() {
  if (isUnmounting) return;
  if (!isDocumentVisible()) return;

  const videoEl = getVideoElement();
  if (!videoEl) return;

  prepareVideoElement(videoEl);
  pauseInactiveVideo();

  if (!videoEl.currentSrc && !videoEl.src) return;

  if (videoEl.readyState === 0) {
    videoEl.load?.();
    return;
  }

  const playResult = videoEl.play?.();
  if (playResult && typeof playResult.catch === "function") {
    playResult.catch(() => {
      if (!isDocumentVisible() || playbackRetryCount >= MAX_PLAYBACK_RETRIES)
        return;
      playbackRetryCount += 1;
      queueActiveVideoPlayback(PLAYBACK_RETRY_DELAY);
    });
  }
}

function queueActiveVideoPlayback(delay = 0) {
  if (isUnmounting) return;
  stopPlaybackRetry();

  const run = () => {
    playbackRetryTimer = null;
    nextTick(() => {
      ensureActiveVideoPlayback();
    });
  };

  if (delay > 0) {
    playbackRetryTimer = setTimeout(run, delay);
  } else {
    run();
  }
}

function startRotation() {
  stopRotation();
  if (isHovering) return;
  rotationTimer = setTimeout(() => {
    const count = heroSlides.value.length || 1;
    const nextIndex = (activeIndex.value + 1) % count;
    switchToSlide(nextIndex, true);
  }, getRotationInterval());
}

function pauseRotation() {
  isHovering = true;
  stopRotation();
}

function resumeRotation() {
  isHovering = false;
  startRotation();
}

function handleTouchStart(event) {
  if (!event.touches || event.touches.length !== 1) return;
  touchStartX = event.touches[0].clientX;
  // 手势期间暂停自动轮播：6s 起步的轮转定时器若恰好落在手势窗口里，
  // 会先自动切一张，touchend 的位移判定再切一张，用户看到连跳两张。
  // touchend/touchcancel 恢复计时，桌面 hover 暂停（isHovering）不受影响。
  stopRotation();
}

function handleTouchEnd(event) {
  if (!event.changedTouches || event.changedTouches.length !== 1) return;
  const deltaX = event.changedTouches[0].clientX - touchStartX;
  touchStartX = 0;
  if (Math.abs(deltaX) < SWIPE_THRESHOLD) {
    startRotation();
    return;
  }
  const count = heroSlides.value.length || 1;
  if (deltaX < 0) {
    activeIndex.value = (activeIndex.value + 1) % count;
  } else {
    activeIndex.value = (activeIndex.value - 1 + count) % count;
  }
  switchToSlide(activeIndex.value);
  startRotation();
}

function handleTouchCancel() {
  touchStartX = 0;
  // 手势被系统打断（边缘滑动/来电等）不会派发 touchend：恢复轮播，
  // 避免从这一次起自动轮播永远停摆。
  startRotation();
}

function switchToSlide(index, auto = false) {
  if (index === activeIndex.value && auto) return;
  activeIndex.value = index;
  const slide = heroSlides.value[index];
  const videoSrc = slide?.video || "";
  if (!heroVideoEnabled.value) {
    clearVideoSlots();
    pauseAllVideos();
    if (auto) startRotation();
    return;
  }

  if (!videoSrc) {
    resetPlaybackRetry();
    clearVideoSlots();
    pauseAllVideos();
    if (auto) startRotation();
    return;
  }

  // 优化：检查当前活跃 slot 是否已加载该视频，避免重复加载
  const currentSlotSrc =
    activeVideoSlot.value === "a" ? videoSlotA.value : videoSlotB.value;
  if (currentSlotSrc === videoSrc) {
    // 当前 slot 已是目标视频，直接显示
    videoReady.value = true;
    queueActiveVideoPlayback();
    if (auto) startRotation();
    return;
  }

  // 优化：检查另一个 slot 是否已缓存该视频
  const otherSlot = activeVideoSlot.value === "a" ? "b" : "a";
  const otherSlotSrc = otherSlot === "a" ? videoSlotA.value : videoSlotB.value;
  if (otherSlotSrc === videoSrc) {
    // 另一个 slot 已缓存该视频，直接切换
    resetPlaybackRetry();
    activeVideoSlot.value = otherSlot;
    videoReady.value = true;
    queueActiveVideoPlayback();
    if (auto) startRotation();
    return;
  }

  // 需要加载新视频，使用非活跃 slot
  const nextSlot = otherSlot;
  if (nextSlot === "a") {
    videoSlotA.value = videoSrc;
  } else {
    videoSlotB.value = videoSrc;
  }
  resetPlaybackRetry();
  videoReady.value = false;
  activeVideoSlot.value = nextSlot;
  queueActiveVideoPlayback();
  if (auto) startRotation();
}

function activateSlide(index) {
  stopRotation();
  switchToSlide(index);
  startRotation();
}

function onVideoACanPlay() {
  markVideoReady("a");
}

function onVideoBCanPlay() {
  markVideoReady("b");
}

function onVideoALoadedData() {
  markVideoReady("a");
}

function onVideoBLoadedData() {
  markVideoReady("b");
}

function markVideoReady(slot) {
  if (activeVideoSlot.value !== slot) return;
  videoReady.value = true;
  // 首次渲染帧保留 --instant（无过渡立即显示），渲染完成后关闭，轮播切换恢复淡入
  if (instantVideoReveal.value) {
    nextTick(() => {
      instantVideoReveal.value = false;
    });
  }
  queueActiveVideoPlayback();
}

function onVideoPlaying(slot) {
  if (activeVideoSlot.value === slot) {
    resetPlaybackRetry();
  }
}

function onVideoPaused(slot) {
  if (!isUnmounting && activeVideoSlot.value === slot && isDocumentVisible()) {
    queueActiveVideoPlayback(PLAYBACK_RETRY_DELAY);
  }
}

function onVideoMetadata(event, slot) {
  const videoEl = event.target;
  const slotSrc = slot === "a" ? videoSlotA.value : videoSlotB.value;
  const src = slotSrc || (videoEl?.src || "").split("#")[0];
  const duration = videoEl?.duration;
  if (src && duration && Number.isFinite(duration) && duration > 0) {
    videoDurations.set(src, duration);
  }
}

watch(activeSlide, (slide) => {
  if (!heroVideoEnabled.value) return;
  if (!slide?.video) return;
  const currentSlotSrc =
    activeVideoSlot.value === "a" ? videoSlotA.value : videoSlotB.value;
  if (currentSlotSrc === slide.video) {
    queueActiveVideoPlayback();
    return;
  }
  switchToSlide(activeIndex.value);
});

function handleVisibilityChange() {
  if (typeof document === "undefined") return;
  if (document.visibilityState === "hidden") {
    stopRotation();
    stopPlaybackRetry();
    pauseAllVideos();
  } else {
    startRotation();
    if (heroVideoEnabled.value) {
      queueActiveVideoPlayback();
    } else {
      scheduleHeroVideoEnable();
    }
  }
}

onMounted(() => {
  startRotation();
  bodyResizeObserver = watchBodyWidth() || null;
  // 字体异步就位后必须重量一次：首帧量到的是 fallback 字形高度，
  // 比真实中文字形矮几个像素，锁出来的 min-height 偏小，切到长文案那帧仍会跳一下。
  if (typeof document !== "undefined" && document.fonts?.ready) {
    document.fonts.ready.then(() => {
      reserveTallestPanel();
    });
  }
  // 首屏视频是 LCP 元素：不等 idle 回调，立即启动加载，避免把 ~1.2s 的空等计入 LCP。
  // 慢网络/移动端/减弱动效场景由 shouldEnableHeroVideo() 在内部拦截。
  enableHeroVideo();
  if (typeof document !== "undefined") {
    document.addEventListener("visibilitychange", handleVisibilityChange);
  }

  // 滚出视口暂停轮播，进入视口恢复，避免离屏空转开销
  if (typeof window !== "undefined" && "IntersectionObserver" in window) {
    heroVisibilityObserver = new IntersectionObserver(
      (entries) => {
        if (entries[0]?.isIntersecting) {
          startRotation();
        } else {
          stopRotation();
        }
      },
      { threshold: 0 },
    );
    if (heroSectionRef.value) {
      heroVisibilityObserver.observe(heroSectionRef.value);
    }
  }
});

onBeforeUnmount(() => {
  isUnmounting = true;
  clearVideoEnableSchedule();
  stopRotation();
  stopPlaybackRetry();
  pauseAllVideos();
  if (heroVisibilityObserver) {
    heroVisibilityObserver.disconnect();
    heroVisibilityObserver = null;
  }
  if (bodyResizeObserver) {
    bodyResizeObserver.disconnect();
    bodyResizeObserver = null;
  }
  if (measureRafId && typeof window !== "undefined") {
    window.cancelAnimationFrame(measureRafId);
    measureRafId = 0;
  }
  if (typeof document !== "undefined") {
    document.removeEventListener("visibilitychange", handleVisibilityChange);
  }
});
</script>

<style scoped lang="scss">
// 与 WebsiteLayout 的页头容器（1200）以及首页其它区块保持一致：
// 之前这里写 1280，Hero 内容比页头和下方区块左右各宽 40px，视觉上对不齐。
.container {
  width: min(1200px, calc(100% - 48px));
  margin: 0 auto;
}

@media (max-width: 960px) {
  .container {
    width: calc(100% - 32px);
  }
}

@media (max-width: 640px) {
  .container {
    width: calc(100% - 24px);
  }
}

// 站点头部高度（与 WebsiteLayout 的 .site-header 一致）。
// Hero 需要上移这一段，让背景图铺到头部底下。
$site-header-height: 64px;

.hero-section {
  position: relative;
  /*
   * 上移一个头部高度，让背景图一直铺到页面顶部、垫在头部下面。
   *
   * 头部是 sticky 且不透明，如果 Hero 从头部下沿才开始，图片顶部会被横切出
   * 一条硬边，两块内容看着是拼接的。上移后头部才能以磨砂浮层叠在图上，
   * 与 Hero 自身的遮罩连成一片。
   * padding-top 同步加上同样的高度，抵消位移，内容位置不变。
   */
  margin-top: -$site-header-height;
  padding: (28px + $site-header-height) 0 44px;
  background: $bg-color;
  isolation: isolate;
}

.hero-section::after {
  content: "";
  position: absolute;
  left: 0;
  right: 0;
  bottom: 0;
  height: 96px;
  background: linear-gradient(
    180deg,
    rgba(255, 255, 255, 0) 0%,
    rgba(255, 255, 255, 0.72) 60%,
    #ffffff 100%
  );
  pointer-events: none;
  z-index: 1;
}

.hero-bg {
  position: absolute;
  inset: 0;
  overflow: hidden;
  pointer-events: none;
  z-index: 0;
}

// 视频铺在图片之上：两者都配置时以视频为准，
// 图片充当视频加载中与移动端/弱网（视频被禁用）时的兜底视觉。
.hero-bg__video-wrap {
  position: absolute;
  inset: 0;
  z-index: 1;
}

.hero-bg__video {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  opacity: 0;
  transition: opacity 0.8s ease;
}

@media (min-width: 769px) {
  .hero-bg__video {
    will-change: opacity;
  }
}

.hero-bg__video--active {
  opacity: 1;
}

.hero-bg__video--instant {
  transition: none;
}

.hero-bg__image-wrap {
  position: absolute;
  inset: 0;
  z-index: 0;
}

.hero-bg__image {
  position: absolute;
  inset: 0;
  width: 100%;
  height: 100%;
  object-fit: cover;
  // 靠右展示：图片视觉重心放在没有文字的一侧
  object-position: right center;
}

/*
 * 背景图水平切换（推挤）：旧图向左滑出、新图自右滑入（反向相反）。
 * 两层都是 absolute inset:0、各占满容器宽度，位移取 ±100%，
 * 中途恰好并排、既不重叠也不留缝；外层 .hero-bg 的 overflow:hidden 负责裁边。
 */
.hero-bg-h-next-enter-from {
  transform: translateX(100%);
}

.hero-bg-h-next-leave-to {
  transform: translateX(-100%);
}

.hero-bg-h-prev-enter-from {
  transform: translateX(-100%);
}

.hero-bg-h-prev-leave-to {
  transform: translateX(100%);
}

.hero-bg-h-next-enter-active,
.hero-bg-h-next-leave-active,
.hero-bg-h-prev-enter-active,
.hero-bg-h-prev-leave-active {
  transition: transform 0.5s cubic-bezier(0.4, 0, 0.2, 1);
}

/*
 * 半遮罩。
 *
 * 有文字的一侧（左侧：导航 + 标题 + 按钮）铺半透明白色磨砂，保证可读性；
 * 没有文字的一侧（右侧约 340~420px 的空列）渐变到全透明，让背景图透出来。
 *
 * 磨砂与白色都渐变淡出，靠的是 mask-image 把整个元素（含 backdrop-filter
 * 的效果）一起裁掉 —— 只给 backdrop-filter 做渐变它是做不到的，模糊强度
 * 无法沿轴向变化。不支持 backdrop-filter 的浏览器仍保留白色遮罩，只是不模糊。
 */
.hero-bg__scrim {
  position: absolute;
  inset: 0;
  z-index: 2;
  background: linear-gradient(
    135deg,
    rgba(255, 255, 255, 0.68) 0%,
    rgba(255, 255, 255, 0.38) 52%,
    rgba(255, 255, 255, 0.18) 100%
  );
}

.hero-bg__scrim--frosted {
  background: rgba(255, 255, 255, 0.74);
  backdrop-filter: blur(22px) saturate(1.08);
  -webkit-backdrop-filter: blur(22px) saturate(1.08);
  -webkit-mask-image: linear-gradient(
    90deg,
    #000 0%,
    #000 62%,
    rgba(0, 0, 0, 0.72) 80%,
    rgba(0, 0, 0, 0) 94%
  );
  mask-image: linear-gradient(
    90deg,
    #000 0%,
    #000 62%,
    rgba(0, 0, 0, 0.72) 80%,
    rgba(0, 0, 0, 0) 94%
  );
}

.hero-stage {
  position: relative;
  z-index: 2;
  display: grid;
  grid-template-columns: 220px minmax(0, 1fr) minmax(340px, 420px);
  column-gap: clamp(28px, 3.2vw, 48px);
  row-gap: 20px;
  align-items: center;
  padding: 40px 0 24px;
  min-height: 460px;
}

.hero-rail {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 18px;
}

.hero-rail__item {
  position: relative;
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 52px;
  padding: 14px 20px;
  border: none;
  border-radius: 6px;
  // 非激活项底衬与文字都要足够深：导轨垫在磨砂视频/图片上，
  // 0.36 白底 + 浅字在深色背景帧里几乎不可读（走查 #8），提底衬、加深文字。
  background: rgba(255, 255, 255, 0.55);
  color: #111a34;
  font-size: 16px;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  transition:
    background 0.2s ease,
    color 0.2s ease,
    box-shadow 0.2s ease;
}

.hero-rail__item:hover {
  background: rgba(255, 255, 255, 0.72);
  color: #050b1e;
}

.hero-rail__item:focus-visible {
  outline: none;
  box-shadow: 0 0 0 3px rgba($color-primary, 0.22);
}

.hero-rail__item.is-active {
  background: $color-primary;
  color: #ffffff;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
}

.hero-rail__item.is-active .hero-rail__label {
  color: inherit;
}

.hero-rail__ribbon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
  min-width: 32px;
  height: 20px;
  padding: 0 7px;
  border-radius: 4px;
  color: #ffffff;
  font-size: 11px;
  font-weight: 700;
  line-height: 1;
  letter-spacing: 0.02em;
}

.hero-rail__ribbon--hot {
  background: #e8213a;
  box-shadow: 0 3px 8px rgba(232, 33, 58, 0.24);
}

.hero-rail__ribbon--warm {
  background: #f4651b;
  box-shadow: 0 3px 8px rgba(244, 101, 27, 0.22);
}

.hero-rail__ribbon--new {
  background: $color-primary;
  box-shadow: 0 3px 8px rgba($color-primary, 0.22);
}

.hero-rail__item.is-active .hero-rail__ribbon {
  box-shadow: none;
}

.hero-rail__label {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.hero-rail__arrow {
  flex-shrink: 0;
  font-size: 12px;
  opacity: 0;
  transition: opacity 0.2s ease;
}

.hero-rail__item.is-active .hero-rail__arrow,
.hero-rail__item:hover .hero-rail__arrow {
  opacity: 1;
}

.hero-dots {
  grid-column: 1 / -1;
  display: flex;
  justify-content: center;
  align-items: center;
  gap: 10px;
  margin: 0;
  padding: 4px 0 0;
}

.hero-dots__item {
  width: 28px;
  height: 3px;
  padding: 0;
  border: none;
  border-radius: 999px;
  background: rgba(44, 54, 84, 0.22);
  cursor: pointer;
  transition:
    background 0.2s ease,
    width 0.2s ease;
}

.hero-dots__item:hover {
  background: rgba(44, 54, 84, 0.4);
}

.hero-dots__item:focus-visible {
  outline: none;
  box-shadow: 0 0 0 3px rgba($color-primary, 0.22);
}

.hero-dots__item.is-active {
  width: 44px;
  background: $color-primary;
}

.hero-dots__item.is-active:hover {
  background: $color-primary-hover;
}

.hero-body {
  // 宽屏下正文跨过右侧留白列，标题可以一行铺开而不被挤成两行；
  // 1180px 以下网格只剩两列，媒体查询会把它收回第 2 列。
  grid-column: 2 / 4;
  position: relative;
  display: flex;
  flex-direction: column;
  justify-content: center;
  min-width: 0;
  padding: 8px 0 0;
  // 高度由 reserveTallestPanel() 锁定为最高一块面板，切换时不跳
  min-height: v-bind(bodyMinHeight);
  // 水平切换时裁掉滑出画面的面板，避免溢出到相邻列
  overflow: hidden;
}

.hero-body__panel {
  position: relative;
}

// 离屏测量层：量高用。visibility:hidden 保留布局计算，pointer-events:none 防误触。
// 绝对定位 + 零尺寸，避免它自身参与 .hero-body 的高度计算。
.hero-body__measure {
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
  height: 0;
  overflow: hidden;
  visibility: hidden;
  pointer-events: none;
  z-index: -1;
}

/*
 * 正文水平切换（推挤）：旧面板向左滑出、新面板自右滑入（反向相反）。
 * 切出面板改为 absolute 脱离文档流，容器高度交给切入面板撑起，避免高度跳动；
 * 两者宽度都占满容器、位移取 ±100%，中途并排经过，视觉上就是被「推」出去。
 */
.hero-h-next-enter-from {
  transform: translateX(100%);
}

.hero-h-prev-enter-from {
  transform: translateX(-100%);
}

/*
 * 切出面板：绝对定位铺满 .hero-body 整块。
 *
 * 关键点：脱离文档流必须写在 -leave-active 上，不能只写在 -leave-to。
 * Vue 的 leave 流程是「先挂 -leave-active，下一帧才挂 -leave-to」，
 * 中间那一帧切出面板仍在文档流里，容器高度 = 两块面板相加，
 * Hero 会先长高一截再缩回 —— 这就是点击后「抽一下」的来源。
 * 挂到 -leave-active 上则从第一帧就离流，容器高度全程恒定。
 */
.hero-h-next-leave-active,
.hero-h-prev-leave-active {
  position: absolute;
  inset: 0;
  height: 100%;
}

.hero-h-next-leave-to {
  transform: translateX(-100%);
}

.hero-h-prev-leave-to {
  transform: translateX(100%);
}

.hero-h-next-enter-active,
.hero-h-next-leave-active,
.hero-h-prev-enter-active,
.hero-h-prev-leave-active {
  transition: transform 0.5s cubic-bezier(0.4, 0, 0.2, 1);
}

// 切出面板离流后不参与布局，容器只剩切入面板在撑高度；
// min-height 已锁定为最高面板，两者等高，切换过程高度零变化。
.hero-h-next-leave-to,
.hero-h-prev-leave-to {
  pointer-events: none;
}

.hero-title {
  display: block;
  margin: 0;
  color: #111a34;
  font-size: clamp(34px, 4.2vw, 52px);
  font-weight: 700;
  line-height: 1.14;
  letter-spacing: -0.02em;
  text-wrap: pretty;
}

.hero-desc {
  max-width: 540px;
  margin: 24px 0 0;
  color: rgba(31, 42, 77, 0.78);
  font-size: 15px;
  line-height: 1.7;
  text-wrap: pretty;
}

.hero-actions {
  display: flex;
  align-items: center;
  gap: 14px;
  margin-top: 36px;
}

.hero-cta {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 152px;
  /* 尺寸语言与全站按钮对齐：高度 40px（el-button large / .os-btn 同档），
     圆角跟随 el-button 基线，padding 对齐 .os-btn（0 20px）；
     主 CTA 的强视觉只保留在配色与阴影上，轮廓不再脱节。 */
  height: 40px;
  padding: 0 20px;
  border: none;
  border-radius: var(--el-border-radius-base, 4px);
  font-size: 14px;
  font-weight: 600;
  cursor: pointer;
  transition:
    background 0.2s ease,
    border-color 0.2s ease,
    box-shadow 0.2s ease;
}

.hero-cta:focus-visible {
  outline: none;
  box-shadow: 0 0 0 3px rgba($color-primary, 0.32);
}

.hero-cta--primary {
  background: $color-primary;
  color: #ffffff;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
}

.hero-cta--primary:hover {
  background: $color-primary-hover;
  box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
}

/* 按压态：hover 同色时按下无反馈增量，用 1px 下沉补足「按下去」的手感 */
.hero-cta--primary:active {
  background: $color-primary-hover;
  box-shadow: 0 1px 6px rgba(15, 23, 42, 0.1);
  transform: translateY(1px);
}

.hero-cta--secondary {
  background: #ffffff;
  color: $color-primary;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
  border: 1px solid rgba($color-primary, 0.24);
}

.hero-cta--secondary:hover {
  background: #f5f8ff;
  border-color: rgba($color-primary, 0.44);
  box-shadow: 0 6px 20px rgba(15, 23, 42, 0.08);
}

.hero-mobile-nav {
  display: none;
}

.hero-feature-strip {
  position: relative;
  z-index: 2;
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  margin-top: 32px;
  background: #ffffff;
  border: 1px solid $border-color;
  border-radius: 6px;
  box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06);
}

.hero-feature {
  position: relative;
  padding: 20px 22px;
  border-left: 1px solid rgba($color-primary, 0.08);
  cursor: pointer;
  transition:
    background 0.2s ease,
    color 0.2s ease;
}

.hero-feature:first-child {
  border-left: none;
}

.hero-feature:hover {
  background: #f5f7fa;
}

.hero-feature:hover .hero-feature__title {
  color: $color-primary;
}

.hero-feature:focus-visible {
  outline: none;
  background: #f5f7fa;
  box-shadow: inset 0 0 0 2px rgba($color-primary, 0.34);
}

.hero-feature__kicker {
  display: block;
  color: rgba(31, 42, 77, 0.62);
  font-size: 12px;
  font-weight: 500;
  letter-spacing: 0.04em;
}

.hero-feature__title {
  display: block;
  margin-top: 8px;
  color: #111a34;
  font-size: 15px;
  font-weight: 600;
  line-height: 1.45;
}

.hero-feature__desc {
  margin: 8px 0 0;
  color: rgba(31, 42, 77, 0.68);
  font-size: 12px;
  line-height: 1.7;
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

@media (max-width: 1180px) {
  // 右侧空列在 1180px 以下消失，正文铺满剩余宽度，
  // 遮罩相应右移淡出点，避免文字右半段压在没磨砂的图上。
  .hero-bg__scrim--frosted {
    -webkit-mask-image: linear-gradient(
      90deg,
      #000 0%,
      #000 62%,
      rgba(0, 0, 0, 0.62) 84%,
      rgba(0, 0, 0, 0.22) 100%
    );
    mask-image: linear-gradient(
      90deg,
      #000 0%,
      #000 62%,
      rgba(0, 0, 0, 0.62) 84%,
      rgba(0, 0, 0, 0.22) 100%
    );
  }

  .hero-stage {
    grid-template-columns: 220px minmax(0, 1fr);
    grid-template-rows: auto auto auto;
    column-gap: clamp(20px, 3vw, 36px);
    row-gap: 16px;
    padding: 28px 0 16px;
    min-height: 0;
    align-items: start;
  }

  .hero-rail {
    padding-top: 8px;
  }

  .hero-rail__item {
    min-height: 46px;
    padding: 12px 16px;
    font-size: 15px;
  }

  .hero-body {
    grid-column: 2;
    grid-row: 1;
  }

  .hero-desc {
    margin-top: 18px;
  }

  .hero-actions {
    margin-top: 26px;
  }

  .hero-feature-strip {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    margin-top: 24px;
  }

  .hero-feature:nth-child(4),
  .hero-feature:nth-child(5) {
    border-left: none;
    border-top: 1px solid rgba($color-primary, 0.08);
  }

  .hero-feature:nth-child(5) {
    border-left: 1px solid rgba($color-primary, 0.08);
  }
}

@media (max-width: 960px) {
  // 单列布局：文字横向铺满，没有「无字的一侧」了。
  // 改为纵向渐变 —— 主体仍磨砂，底部渐透让图片露出来。
  .hero-bg__scrim--frosted {
    background: rgba(255, 255, 255, 0.78);
    -webkit-mask-image: linear-gradient(
      180deg,
      #000 0%,
      #000 58%,
      rgba(0, 0, 0, 0.55) 100%
    );
    mask-image: linear-gradient(
      180deg,
      #000 0%,
      #000 58%,
      rgba(0, 0, 0, 0.55) 100%
    );
  }

  .hero-section {
    // 顶部同样要加上头部高度，位移与桌面端一致
    padding: (20px + $site-header-height) 0 28px;
  }

  .hero-stage {
    grid-template-columns: 1fr;
    gap: 18px;
    padding: 12px 0 4px;
    min-height: 0;
    align-items: start;
  }

  .hero-rail {
    flex-direction: row;
    flex-wrap: nowrap;
    gap: 8px;
    padding: 0 0 4px;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
  }

  .hero-rail::-webkit-scrollbar {
    display: none;
  }

  .hero-rail__item {
    flex: 0 0 auto;
    width: auto;
    min-height: 0;
    padding: 8px 16px;
    border-radius: 999px;
    font-size: 14px;
    background: rgba(255, 255, 255, 0.7);
  }

  .hero-rail__item.is-active {
    background: $color-primary;
  }

  .hero-rail__arrow {
    display: none;
  }

  .hero-dots {
    display: none;
  }

  .hero-body {
    grid-column: 1;
    grid-row: auto;
    padding-top: 0;
  }

  .hero-desc {
    margin-top: 16px;
  }

  .hero-actions {
    margin-top: 22px;
  }

  .hero-feature-strip {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    margin-top: 22px;
  }

  .hero-feature {
    padding: 16px 18px;
    border-left: none !important;
    border-top: 1px solid rgba($color-primary, 0.08);
  }

  .hero-feature:nth-child(-n + 2) {
    border-top: none;
  }

  .hero-feature:nth-child(odd) {
    border-right: 1px solid rgba($color-primary, 0.08);
  }

  .hero-feature:last-child:nth-child(odd) {
    grid-column: 1 / -1;
    border-right: none;
  }
}

@media (max-width: 640px) {
  .hero-section {
    // 同上：位移恒定为一个头部高度
    padding: (16px + $site-header-height) 0 24px;
  }

  .hero-rail {
    display: none;
  }

  .hero-title {
    font-size: clamp(24px, 7vw, 32px);
  }

  .hero-desc {
    font-size: 14px;
    line-height: 1.8;
    margin-top: 14px;
  }

  .hero-actions {
    flex-wrap: nowrap;
    gap: 10px;
    margin-top: 20px;
  }

  .hero-cta {
    flex: 1 1 0;
    min-width: 0;
    height: 40px;
    padding: 0 14px;
    font-size: 14px;
    border-radius: var(--el-border-radius-base, 4px);
  }

  .hero-cta--primary,
  .hero-cta--secondary {
    box-shadow: none;
  }

  .hero-mobile-nav {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 14px;
    padding: 6px 0 0;
  }

  .hero-mobile-nav__dots {
    display: flex;
    align-items: center;
    gap: 6px;
  }

  /* 圆点视觉保持 6px/20px 不变，热区扩到 ≥24px（Lighthouse target-size）：
     按钮盒 24px，圆点用 ::before 画在中心 */
  .hero-mobile-nav__dot {
    position: relative;
    width: 24px;
    height: 24px;
    padding: 0;
    border: none;
    border-radius: 50%;
    background: transparent;
    cursor: pointer;
    transition: background 0.2s ease;
  }

  .hero-mobile-nav__dot::before {
    content: "";
    position: absolute;
    top: 50%;
    left: 50%;
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: rgba(44, 54, 84, 0.22);
    transform: translate(-50%, -50%);
    transition:
      background 0.2s ease,
      width 0.2s ease;
  }

  .hero-mobile-nav__dot.is-active {
    width: 36px;

    &::before {
      width: 20px;
      height: 6px;
      background: $color-primary;
    }
  }

  .hero-feature-strip {
    grid-template-columns: 1fr;
    margin-top: 18px;
    border-radius: 6px;
  }

  .hero-feature {
    padding: 16px 18px;
    border: none !important;
    border-top: 1px solid rgba($color-primary, 0.08) !important;
  }

  .hero-feature:first-child {
    border-top: none !important;
  }

  .hero-feature:last-child:nth-child(odd) {
    grid-column: auto;
  }

  .hero-feature__kicker {
    font-size: 12px;
  }

  .hero-feature__title {
    margin-top: 6px;
    font-size: 14px;
  }

  .hero-feature__desc {
    margin-top: 6px;
    font-size: 13px;
  }
}

@media (max-width: 480px) {
  .hero-title {
    font-size: clamp(22px, 7.5vw, 28px);
    line-height: 1.22;
  }

  .hero-desc {
    margin-top: 12px;
  }

  .hero-cta {
    height: 40px;
    padding: 0 10px;
    font-size: 13px;
  }
}

@media (prefers-reduced-motion: reduce) {
  .hero-rail__item,
  .hero-dots__item,
  .hero-cta,
  .hero-feature,
  .hero-rail__arrow {
    transition-duration: 0.01ms !important;
  }

  // 减弱动效：轮播水平切换改为瞬时，不做位移动画
  .hero-h-next-enter-active,
  .hero-h-next-leave-active,
  .hero-h-prev-enter-active,
  .hero-h-prev-leave-active,
  .hero-bg-h-next-enter-active,
  .hero-bg-h-next-leave-active,
  .hero-bg-h-prev-enter-active,
  .hero-bg-h-prev-leave-active {
    transition-duration: 0.01ms !important;
  }
}
</style>
