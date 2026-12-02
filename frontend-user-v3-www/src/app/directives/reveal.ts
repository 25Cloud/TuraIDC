import type { Directive } from "vue";

/**
 * 区块进入视口时上浮淡入。
 *
 * 首页各 section 原本加载完就静止，滚动时没有任何反馈，整页读起来像一张长图。
 * 这里用 IntersectionObserver 给每个 section 加一次性入场，只做 opacity + 位移，
 * 不碰布局、不阻塞首屏：Hero 不参与（第一眼必须立即可见），只给下方区块用。
 *
 * 约定：
 * - 元素加 `reveal-init` 进入初始态，进入视口后加 `is-revealed`，样式写在 global.scss
 * - 只触发一次，进入后立刻 unobserve，避免来回滚动反复动画
 * - 挂载 2.5s 后仍未进入视口的元素由兜底定时器强制显示：
 *   不滚动的整页截图/打印/渲染爬虫/Ctrl+F 场景没有滚动事件，不能把它们藏成空白
 * - 系统开了「减少动态效果」时直接落到终态，不做位移
 * - 浏览器不支持 IntersectionObserver 时同样直接显示，不能因为动效把内容藏死
 */

const REVEALED_CLASS = "is-revealed";
const INIT_CLASS = "reveal-init";

// 不滚动的兜底时长：打开页面后一直不滚（整页截图、渲染爬虫、Ctrl+F 定位前的静止期），
// 视口外的区块不能永远停在 opacity:0——走查实证这就是「首页 3904px 大空白」的成因。
// 挂载后超过该时长仍未进入视口的区块强制落终态：动效只提前不延后，藏内容绝不超过 2.5s。
const FALLBACK_MS = 2500;

let observer: IntersectionObserver | null = null;
const fallbackTimers = new Map<HTMLElement, number>();

function revealNow(el: HTMLElement) {
  const timer = fallbackTimers.get(el);
  if (timer !== undefined) {
    window.clearTimeout(timer);
    fallbackTimers.delete(el);
  }
  el.classList.add(REVEALED_CLASS);
  observer?.unobserve(el);
}

function prefersReducedMotion(): boolean {
  if (typeof window === "undefined" || !window.matchMedia) return false;
  return window.matchMedia("(prefers-reduced-motion: reduce)").matches;
}

function ensureObserver(): IntersectionObserver | null {
  if (typeof window === "undefined" || !("IntersectionObserver" in window))
    return null;
  if (observer) return observer;

  observer = new IntersectionObserver(
    (entries) => {
      for (const entry of entries) {
        if (entry.isIntersecting) {
          revealNow(entry.target as HTMLElement);
          continue;
        }
        // 首次派发时元素已在视口上方 = 页面在挂载前后发生过跳滚（锚点直达/拖滚到底），
        // 该元素不会再有「从下方进入视口」的动效时刻，继续藏只会留下空白窗口。
        if (entry.boundingClientRect.top < 0) {
          revealNow(entry.target as HTMLElement);
        }
      }
    },
    // 底部预留 12%：元素刚露头一点点就触发，用户不会盯着空白等
    { rootMargin: "0px 0px -12% 0px", threshold: 0.06 },
  );

  return observer;
}

export const reveal: Directive<HTMLElement> = {
  mounted(el) {
    if (prefersReducedMotion()) {
      el.classList.add(REVEALED_CLASS);
      return;
    }

    // 挂载时已在首视口内、或其顶部已被滚动越过（跳滚直达 / 锚点跳转 / 先滚后挂载）：
    // 直接落终态。这些场景不存在「从视口下方进入」的动效语义，
    // 继续藏进 reveal-init 只会产出「滚过了却看不见」的空白（走查问题 #1 的残留窗口）。
    if (el.getBoundingClientRect().top < window.innerHeight) {
      el.classList.add(REVEALED_CLASS);
      return;
    }

    el.classList.add(INIT_CLASS);

    const io = ensureObserver();
    if (!io) {
      el.classList.add(REVEALED_CLASS);
      return;
    }

    io.observe(el);

    // 兜底定时器：无论是否进入过视口，挂载 2.5s 后强制落终态。
    // 提前进入视口走 IntersectionObserver 的正常入场，定时器只是上限。
    const timer = window.setTimeout(() => revealNow(el), FALLBACK_MS);
    fallbackTimers.set(el, timer);
  },

  unmounted(el) {
    const timer = fallbackTimers.get(el);
    if (timer !== undefined) {
      window.clearTimeout(timer);
      fallbackTimers.delete(el);
    }
    observer?.unobserve(el);
  },
};
