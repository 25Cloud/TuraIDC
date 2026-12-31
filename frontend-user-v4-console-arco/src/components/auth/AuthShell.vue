<template>
  <div class="auth-shell" :class="`auth-shell--${page}`">
    <header class="auth-shell__header">
      <a class="auth-brand" :href="home">
        <template v-if="branding.brandingResolved">
          <img v-if="logo && !logoFailed" :src="logo" :alt="branding.siteName" @error="logoFailed = true" />
          <strong v-else>{{ branding.siteName }}</strong>
        </template>
        <span>{{ $t('clientAuth.shell.brandContext') }}</span>
      </a>
      <nav class="auth-tools">
        <button type="button" class="auth-back" @click="goBack"><icon-left />{{ $t('clientAuth.shell.back') }}</button>
        <a :href="home" class="auth-home">{{ $t('clientAuth.shell.home') }}</a>
        <a-dropdown trigger="click" position="br">
          <button type="button" class="auth-language" :aria-label="$t('layout.setting.language')">
            <icon-translate />{{ $t('lang') }}<icon-down />
          </button>
          <template #content>
            <a-doption v-for="item in languageList" :key="item.value" @click="changeLocale(item.value)">
              {{ item.label }}
            </a-doption>
          </template>
        </a-dropdown>
      </nav>
    </header>

    <main class="auth-shell__content">
      <section class="auth-card" :aria-label="title">
        <router-link v-if="navTo" :to="navTo" class="auth-card__switch">{{ navLinkText }}</router-link>
        <h1 v-if="page === 'register' || page === 'recovery'">{{ title }}</h1>
        <slot />
      </section>
      <aside v-if="heroTitle" class="auth-guide">
        <h2>{{ $t(heroTitle, { site: branding.siteName }) }}</h2>
        <p>{{ heroDescription }}</p>
        <a :href="buildPublicSiteUrl('/products')">{{ $t('clientAuth.register.viewCatalog') }}<icon-right /></a>
      </aside>
    </main>

    <footer class="auth-shell__footer">
      <nav>
        <a :href="buildPublicSiteUrl('/help')" target="_blank" rel="noopener">{{ $t('clientAuth.shell.help') }}</a>
        <a :href="branding.termsUrl || buildPublicSiteUrl('/terms')" target="_blank" rel="noopener">
          {{ $t('clientAuth.shell.terms') }}
        </a>
        <a :href="branding.privacyUrl || buildPublicSiteUrl('/privacy')" target="_blank" rel="noopener">
          {{ $t('clientAuth.shell.privacy') }}
        </a>
      </nav>
      <span>Copyright © {{ currentYear }} {{ branding.siteName }}</span>
      <p
        v-if="branding.icpRecord || branding.valueAddedLicense || branding.publicSecurityRecord"
        class="auth-shell__meta"
      >
        <span v-if="branding.valueAddedLicense">
          {{ $t('layout.footer.valueAddedLicense') }}
          <a :href="branding.valueAddedLicenseLink" target="_blank" rel="noopener noreferrer">{{
            branding.valueAddedLicense
          }}</a>
        </span>
        <span v-if="branding.icpRecord">
          {{ $t('layout.footer.icpRecord') }}
          <a :href="branding.icpFilingLink" target="_blank" rel="noopener noreferrer">{{ branding.icpRecord }}</a>
        </span>
        <span v-if="branding.publicSecurityRecord">
          {{ $t('layout.footer.publicSecurityRecord') }}
          <a :href="branding.publicSecurityFilingLink" target="_blank" rel="noopener noreferrer">{{
            branding.publicSecurityRecord
          }}</a>
        </span>
      </p>
    </footer>
  </div>
</template>
<script setup lang="ts">
import { IconDown, IconLeft, IconRight, IconTranslate } from '@arco-design/web-vue/es/icon';
import { computed, ref, watch } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import { useRouter } from 'vue-router';

import { useSiteBrandingStore } from '@/app/stores/siteBranding';
import { languageList } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { buildPublicSiteUrl } from '@/utils/publicSite';

defineProps<{
  page: 'login' | 'register' | 'recovery' | 'status';
  title: string;
  navLinkText?: string;
  navTo?: RouteLocationRaw;
  heroTitle?: string;
  heroDescription?: string;
}>();

const branding = useSiteBrandingStore();
const router = useRouter();
const { changeLocale } = useLocale();
const currentYear = new Date().getFullYear();
const home = computed(() => branding.frontendUrl || buildPublicSiteUrl('/'));
// 与控制台品牌口径一致：控制台图标优先，其次站点 logo。
const logo = computed(() => branding.clientConsoleIcon || branding.siteLogo);
const logoFailed = ref(false);
watch(logo, () => {
  logoFailed.value = false;
});

function goBack() {
  if (window.history.length > 1) router.back();
  else window.location.assign(home.value);
}
</script>
<style scoped lang="less">
.auth-shell {
  --auth-page: #eaebef;
  --auth-panel: #fff;
  --auth-text: #000;
  --auth-muted: #4b5b76;
  --auth-link: #0052d9;
  --auth-switch: #003cab;
  --auth-tint: #e8f0ff;
  --auth-line: #e3e6eb;
  --auth-placeholder: #697a94;
  --auth-action: #0052d9;
  --auth-action-hover: #003cab;
  display: flex;
  flex-direction: column;
  min-height: 100vh;
  min-height: 100svh;
  background: var(--auth-page) right center / cover no-repeat;
  color: var(--auth-text);
  font:
    14px/24px 'PingFang SC',
    'Helvetica Neue',
    Arial,
    'Hiragino Sans GB',
    'Microsoft YaHei UI',
    'Microsoft YaHei',
    SimSun,
    sans-serif;

  &--login {
    background-image: url('../../assets/auth-login.jpg');
  }

  &--register {
    background-image: url('../../assets/auth-register.jpg');
  }

  a,
  button {
    font: inherit;
    color: inherit;
    text-decoration: none;
  }

  button {
    padding: 0;
    border: 0;
    background: none;
    cursor: pointer;
  }

  a:hover,
  button:hover {
    color: var(--auth-link);
  }
}

:root[theme-mode='dark'] .auth-shell,
body[arco-theme='dark'] .auth-shell {
  --auth-page: #101927;
  --auth-panel: #1b2535;
  --auth-text: #f1f5ff;
  --auth-muted: #bdc9de;
  --auth-link: #8bbaff;
  --auth-switch: #aacaff;
  --auth-tint: #233c62;
  --auth-line: #42536d;
  --auth-placeholder: #9caec7;
  --auth-action: #1462dc;
  --auth-action-hover: #0052d9;
  background-blend-mode: multiply;
}

.auth-shell__header,
.auth-brand,
.auth-tools,
.auth-tools button,
.auth-shell__footer nav {
  display: flex;
  align-items: center;
}

.auth-shell__header {
  min-height: 56px;
  padding: 0 20px;
  justify-content: space-between;
  gap: 16px;
}

.auth-shell .auth-brand {
  min-width: 0;
  font-size: 16px;
  white-space: nowrap;

  img {
    max-width: min(138px, 100%);
    height: 32px;
    object-fit: contain;
  }

  strong {
    font-size: 21px;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  span {
    border-left: 1px solid currentColor;
    padding-left: 12px;
    margin-left: 12px;
    line-height: 16px;
  }
}

.auth-tools {
  flex: none;
  gap: 24px;

  button {
    gap: 5px;
  }

  .arco-icon-down {
    font-size: 12px;
  }
}

.auth-shell__content {
  display: grid;
  align-items: center;
  grid-template-columns: 432px minmax(0, 360px);
  gap: 60px;
  width: min(852px, calc(100% - 48px));
  flex: 1;
  align-self: center;
  padding: 16px 0;
}

.auth-card {
  position: relative;
  min-width: 0;
  background: var(--auth-panel);
  padding: 48px;

  h1 {
    margin: 0 0 20px;
    font-size: 20px;
    font-weight: 500;
    line-height: 31px;
  }
}

.auth-shell .auth-card__switch {
  position: absolute;
  z-index: 1;
  top: 0;
  right: 0;
  padding: 6px 14px 6px 26px;
  color: var(--auth-switch);
  background: var(--auth-tint);
  clip-path: polygon(0 0, 100% 0, 100% 100%, 16px 100%);
  font-size: 12px;
  line-height: 20px;

  &:hover,
  &:focus-visible {
    text-decoration: underline;
  }
}

.auth-guide {
  align-self: center;
  padding-bottom: 108px;
  overflow-wrap: anywhere;

  h2 {
    font-size: 28px;
    font-weight: 500;
    line-height: 36px;
  }

  p {
    margin: 16px 0;
    color: var(--auth-muted);
  }

  a {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    color: var(--auth-link);

    &:hover {
      text-decoration: underline;
    }
  }
}

.auth-shell__footer {
  display: grid;
  align-content: center;
  justify-items: center;
  min-height: 96px;
  font-size: 12px;
  color: var(--auth-muted);
  text-align: center;
  padding: 12px;

  nav {
    justify-content: center;
    flex-wrap: wrap;
    column-gap: 24px;
  }
}

.auth-shell--recovery,
.auth-shell--status {
  background-color: var(--auth-panel);

  .auth-shell__header {
    border-bottom: 1px solid var(--auth-line);
  }

  .auth-shell__content {
    display: flex;
    justify-content: center;
  }

  .auth-card {
    width: min(100%, 480px);
    padding: 0;

    h1 {
      margin-bottom: 36px;
      font-size: 28px;
      line-height: 40px;
      text-align: center;
    }
  }
}

@media (max-width: 860px) {
  .auth-shell__content {
    display: flex;
    justify-content: center;
  }

  .auth-card {
    width: min(432px, 100%);
  }

  .auth-guide {
    display: none;
  }
}

@media (max-width: 540px) {
  .auth-shell {
    background: var(--auth-panel);
  }

  .auth-shell__header {
    padding: 0 16px;
    gap: 8px;
  }

  .auth-shell .auth-brand {
    img {
      max-width: min(104px, 100%);
      height: 28px;
    }

    span {
      display: none;
    }
  }

  .auth-tools {
    gap: 12px;
    font-size: 13px;

    .auth-home {
      display: none;
    }
  }

  .auth-shell__content {
    width: calc(100% - 40px);
    align-items: flex-start;
    padding-top: 40px;
  }

  .auth-card {
    padding: 0;
  }

  .auth-shell .auth-card__switch {
    top: -40px;
    right: 0;
    padding: 12px 0;
    background: transparent;
    clip-path: none;
    font-size: 14px;
  }

  .auth-shell__footer nav {
    column-gap: 16px;
  }
}
</style>
