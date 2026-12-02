<template>
  <Transition name="cookie-consent" appear>
    <div
      v-if="visible"
      class="cookie-consent"
      ref="bannerRef"
      role="dialog"
      aria-live="polite"
      :aria-label="$t('cookieConsent.title')"
    >
      <div class="cookie-consent__body">
        <p class="cookie-consent__title">{{ $t("cookieConsent.title") }}</p>
        <p class="cookie-consent__text">
          {{
            $t("cookieConsent.message", {
              site: appStore.siteName,
            })
          }}
          <router-link to="/terms">{{
            $t("cookieConsent.termsLink")
          }}</router-link>
          <span class="cookie-consent__divider">·</span>
          <router-link to="/privacy">{{
            $t("cookieConsent.privacyLink")
          }}</router-link>
        </p>
      </div>
      <div class="cookie-consent__actions">
        <el-button size="small" @click="reject">{{
          $t("cookieConsent.reject")
        }}</el-button>
        <el-button size="small" type="primary" @click="accept">
          {{ $t("cookieConsent.accept") }}
        </el-button>
      </div>
    </div>
  </Transition>
</template>

<script setup lang="ts">
/**
 * Cookie 使用告知横幅。
 *
 * 口径：本站只使用维持登录态与界面偏好的必要 Cookie / 本地存储，不做跨站跟踪，
 * 因此不弹第三方同意管理面板，只做一次性告知；用户点「知道了」或「仅必要」后
 * 以 localStorage 记忆，不再打扰（隐私政策第四条有对应说明）。
 */
import { nextTick, onMounted, onUnmounted, ref, watch } from "vue";
import { useAppStore } from "@/stores/app";

const STORAGE_KEY = "www_cookie_consent";

const appStore = useAppStore();
const visible = ref(false);
const bannerRef = ref<HTMLElement | null>(null);

// 横幅是 fixed 悬浮层，会压住页面底部的正文与按钮：把自身高度同步成全局变量，
// 页脚用它加 padding-bottom 让位；横幅消失（点掉 / 已同意）时变量归零。
function syncBannerSpace() {
  try {
    const height =
      visible.value && bannerRef.value
        ? Math.round(bannerRef.value.getBoundingClientRect().height + 16)
        : 0;
    document.documentElement.style.setProperty(
      "--www-cookie-banner-space",
      height + "px",
    );
  } catch {
    // 拿不到 DOM 就不让位，横幅退回悬浮遮盖行为
  }
}

watch(visible, () => {
  nextTick(syncBannerSpace);
});

onMounted(() => {
  try {
    const stored = window.localStorage.getItem(STORAGE_KEY) || "";
    if (stored === "") {
      visible.value = true;
    }
  } catch {
    // 隐私模式等 localStorage 不可用的场景：本次会话不再显示，避免每次刷新都弹
  }
  nextTick(syncBannerSpace);
});

onUnmounted(() => {
  try {
    document.documentElement.style.setProperty(
      "--www-cookie-banner-space",
      "0px",
    );
  } catch {
    // 忽略
  }
});

function remember(value: "accepted" | "necessary") {
  try {
    window.localStorage.setItem(STORAGE_KEY, value);
  } catch {
    // 写不进去就只影响本次
  }
  visible.value = false;
}

function accept() {
  remember("accepted");
}

function reject() {
  remember("necessary");
}
</script>

<style scoped lang="scss">
/* 悬浮横幅会压住页面底部内容：高度同步进 --www-cookie-banner-space，
   由 body 的 padding-bottom 统一让位（对三种页脚形态都生效）。
   style 是 scoped 的，body 必须用 :global 才能命中根元素。 */
:global(body) {
  padding-bottom: var(--www-cookie-banner-space, 0px);
}

.cookie-consent {
  position: fixed;
  left: 16px;
  right: 16px;
  bottom: 16px;
  /* 层级语义：横幅是全局常驻的低优先级提示，必须被用户主动打开的浮层盖住——
     手机菜单面板（z-index 99）展开时要盖住横幅底部的语言行；Element Plus 的
     dialog / dropdown / message 等弹层（默认 2000+）也都在其上。
     此前 2100 会压住手机菜单，属于层级倒挂。 */
  z-index: 90;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
  max-width: 960px;
  margin: 0 auto;
  padding: 14px 20px;
  border: 1px solid #e5eaf3;
  border-radius: $base-border-radius;
  background: rgba(255, 255, 255, 0.96);
  box-shadow: 0 10px 30px rgba(15, 23, 42, 0.16);
  backdrop-filter: blur(6px);
  -webkit-backdrop-filter: blur(6px);
}

.cookie-consent__body {
  min-width: 0;
}

.cookie-consent__title {
  margin: 0;
  color: #0f172a;
  font-weight: 600;
  font-size: 14px;
}

.cookie-consent__text {
  margin: 4px 0 0;
  color: #64748b;
  font-size: 13px;
  line-height: 1.6;
}

.cookie-consent__text a {
  color: var(--el-color-primary, #165dff);
  /* 13px 正文里的链接不能只靠颜色区分（axe link-in-text-block serious），
     常显下划线保证可辨识 */
  text-decoration: underline;

  &:hover {
    text-decoration: underline;
  }
}

.cookie-consent__divider {
  margin: 0 6px;
  color: #cbd5e1;
}

.cookie-consent__actions {
  flex-shrink: 0;
  display: flex;
  gap: 8px;
}

.cookie-consent-enter-active,
.cookie-consent-leave-active {
  transition:
    opacity 0.35s ease,
    transform 0.35s cubic-bezier(0.22, 1, 0.36, 1);
}

.cookie-consent-enter-from,
.cookie-consent-leave-to {
  opacity: 0;
  transform: translateY(16px);
}

@media (max-width: 768px) {
  .cookie-consent {
    flex-direction: column;
    align-items: stretch;
    gap: 10px;
  }

  .cookie-consent__actions {
    justify-content: flex-end;
  }
}
</style>
