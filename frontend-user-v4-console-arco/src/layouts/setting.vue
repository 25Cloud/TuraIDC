<template>
  <a-drawer
    v-model:visible="showSettingPanel"
    :width="480"
    :drawer-style="{ maxWidth: '100vw' }"
    :footer="true"
    :title="t('layout.setting.title')"
    closable
    class="setting-drawer-container"
    @cancel="handleCloseDrawer"
  >
    <div class="setting-container">
      <a-form :model="formData" :label-col-props="{ span: 14 }" :wrapper-col-props="{ span: 10 }">
        <div class="setting-group-title">{{ t('layout.setting.theme.mode') }}</div>
        <a-radio-group
          type="button"
          :model-value="formData.mode"
          class="setting-options"
          @update:model-value="(value) => updateSetting('mode', String(value))"
        >
          <a-radio v-for="item in MODE_OPTIONS" :key="item.type" :value="item.type" class="setting-mode-option"
            ><component :is="getModeIcon(item.type)" /><span>{{ item.text }}</span></a-radio
          >
        </a-radio-group>
        <div class="setting-group-title">{{ t('layout.setting.language') }}</div>
        <a-radio-group type="button" :model-value="locale" class="setting-language-radio" @change="handleLanguageChange"
          ><a-radio v-for="item in languageList" :key="String(item.value)" :value="String(item.value)">{{
            item.label
          }}</a-radio></a-radio-group
        >
        <div class="setting-group-title">{{ t('layout.setting.theme.color') }}</div>
        <div class="setting-colors">
          <a-radio-group
            type="button"
            :model-value="selectedBrandTheme"
            class="setting-options"
            @update:model-value="(value) => updateBrandTheme(String(value))"
            ><a-radio v-for="item in DEFAULT_COLOR_OPTIONS" :key="item" :value="item" class="setting-layout-color-group"
              ><color-container :value="item" /></a-radio
          ></a-radio-group>
          <a-color-picker
            :model-value="formData.brandTheme"
            format="hex"
            disabled-alpha
            :show-preset="false"
            :show-history="false"
            :aria-label="t('layout.setting.theme.color')"
            @change="changeColor"
          />
        </div>
        <p v-if="brandThemeOverridden" class="setting-theme-follow">
          {{ t('layout.setting.theme.followSiteHint') }}
          <a-link @click="resetBrandThemeToSite">{{ t('layout.setting.theme.followSite') }}</a-link>
        </p>
        <div class="setting-group-title">{{ t('layout.setting.navigationLayout') }}</div>
        <a-radio-group
          type="button"
          :model-value="formData.layout"
          class="setting-options"
          @update:model-value="(value) => updateSetting('layout', String(value))"
          ><a-radio v-for="item in LAYOUT_OPTION" :key="item" :value="item"
            ><thumbnail :src="getThumbnailUrl(item)" /></a-radio
        ></a-radio-group>
        <a-form-item
          v-show="formData.layout === 'side'"
          :label="t('layout.setting.fixedSidebar')"
          field="isSidebarFixed"
          ><a-switch
            :model-value="formData.isSidebarFixed"
            @update:model-value="(value) => updateSetting('isSidebarFixed', Boolean(value))"
        /></a-form-item>
        <div class="setting-group-title">{{ t('layout.setting.displaySwitch.title') }}</div>
        <a-form-item :label="t('layout.setting.sideMode')" field="sideMode"
          ><a-radio-group
            type="button"
            :model-value="formData.sideMode"
            @update:model-value="(value) => updateSetting('sideMode', String(value))"
            ><a-radio value="light">{{ t('layout.setting.theme.options.light') }}</a-radio
            ><a-radio value="dark">{{ t('layout.setting.theme.options.dark') }}</a-radio></a-radio-group
          ></a-form-item
        >
        <a-form-item
          v-show="formData.layout === 'side'"
          :label="t('layout.setting.displaySwitch.showHeader')"
          field="showHeader"
          ><a-switch
            :model-value="formData.showHeader"
            @update:model-value="(value) => updateSetting('showHeader', Boolean(value))"
        /></a-form-item>
        <a-form-item :label="t('layout.setting.displaySwitch.showBreadcrumb')" field="showBreadcrumb"
          ><a-switch
            :model-value="formData.showBreadcrumb"
            @update:model-value="(value) => updateSetting('showBreadcrumb', Boolean(value))"
        /></a-form-item>
        <a-form-item :label="t('layout.setting.displaySwitch.useTagTabs')" field="isUseTabsRouter"
          ><a-switch
            :model-value="formData.isUseTabsRouter"
            @update:model-value="(value) => updateSetting('isUseTabsRouter', Boolean(value))"
        /></a-form-item>
      </a-form>
    </div>
    <template #footer
      ><div class="setting-info">
        <a-button type="outline" @click="handleReset"
          ><template #icon><refresh-icon /></template>{{ t('layout.setting.reset') }}</a-button
        >
      </div></template
    >
  </a-drawer>
</template>
<script setup lang="ts">
import { Message } from '@arco-design/web-vue';
import { IconRefresh as RefreshIcon } from '@arco-design/web-vue/es/icon';
import { computed, ref, watch } from 'vue';

import SettingAutoIcon from '@/assets/assets-setting-auto.svg';
import SettingDarkIcon from '@/assets/assets-setting-dark.svg';
import SettingLightIcon from '@/assets/assets-setting-light.svg';
import ColorContainer from '@/components/color/index.vue';
import Thumbnail from '@/components/thumbnail/index.vue';
import { DEFAULT_COLOR_OPTIONS } from '@/config/color';
import STYLE_CONFIG from '@/config/style';
import { languageList, t } from '@/locales';
import { useLocale } from '@/locales/useLocale';
import { useSettingStore } from '@/store';
import { normalizeHexColor } from '@/utils/color';

const settingStore = useSettingStore();
const { changeLocale, localeSwitching, locale } = useLocale();

// 语言包按需加载：加载失败保持当前语言并提示，切换期间忽略其它切换请求。
async function handleLanguageChange(value: unknown) {
  const applied = await changeLocale(String(value));
  if (!applied && !localeSwitching.value) {
    Message.warning(t('common.localeLoadFailed'));
  }
}

const LAYOUT_OPTION = ['side', 'top'];
const LAYOUT_THUMBNAILS = Object.fromEntries(LAYOUT_OPTION.map((item) => [item, createLayoutThumbnail(item)]));

const MODE_OPTIONS = computed(() => [
  { type: 'light', text: t('layout.setting.theme.options.light') },
  { type: 'dark', text: t('layout.setting.theme.options.dark') },
  { type: 'auto', text: t('layout.setting.theme.options.auto') },
]);

const initStyleConfig = () => {
  const styleConfig = { ...STYLE_CONFIG };
  for (const key in styleConfig) {
    if (Object.hasOwn(styleConfig, key)) {
      (styleConfig[key as keyof typeof STYLE_CONFIG] as any) = settingStore[key as keyof typeof STYLE_CONFIG];
    }
  }

  return styleConfig;
};

const formData = ref({ ...initStyleConfig() });

const selectedBrandTheme = computed(() => {
  const current = normalizeHexColor(formData.value.brandTheme);
  return DEFAULT_COLOR_OPTIONS.find((item) => normalizeHexColor(item) === current) || formData.value.brandTheme;
});

// 用户手动改过品牌色才显示「恢复站点色」入口；没改过时界面本身就是站点色
const brandThemeOverridden = computed(() => settingStore.brandThemeOverridden === true);

function resetBrandThemeToSite() {
  settingStore.resetBrandThemeToSite();
  // 仅同步抽屉快照；跟随站点操作不经过个人改色入口。
  formData.value.brandTheme = settingStore.brandTheme;
}

// 打开设置抽屉前从 store 刷新表单快照：用户在个人设置等处改了主题后，
// 使用最新快照，避免重新打开面板时显示用户修改前的主题。
watch(
  () => settingStore.showSettingPanel,
  (visible) => {
    if (!visible) {
      return;
    }
    const fresh = { ...STYLE_CONFIG } as Record<keyof typeof STYLE_CONFIG, unknown>;
    for (const key of Object.keys(STYLE_CONFIG) as Array<keyof typeof STYLE_CONFIG>) {
      if (settingStore[key] !== undefined) {
        fresh[key] = settingStore[key];
      }
    }
    formData.value = fresh as typeof STYLE_CONFIG;
  },
);

const showSettingPanel = computed({
  get() {
    return settingStore.showSettingPanel;
  },
  set(newVal: boolean) {
    settingStore.updateConfig({
      showSettingPanel: newVal,
    });
  },
});

const changeColor = (hex: string) => {
  const color = normalizeHexColor(hex);
  // Arco 在外部同步颜色时也会触发 change；相同颜色的格式变化不算个人改色。
  if (!color || color === normalizeHexColor(settingStore.brandTheme)) return;
  updateSetting('brandTheme', color);
};

function updateBrandTheme(value: string) {
  const color = normalizeHexColor(value);
  if (!color) return;
  formData.value.brandTheme = color;
  if (color === normalizeHexColor(settingStore.brandTheme)) return;
  settingStore.updateConfig({ brandTheme: color });
}

/**
 * 抽屉关闭后把焦点还给页头的设置按钮（[data-setting-trigger]）。
 *
 * Arco 抽屉关闭后焦点可能留在已移出屏外的抽屉容器或 body 上，下一次 Tab 只能从页头重来。
 * 等关闭动画走完再还焦点，避免抽屉的焦点管理把焦点拉回。
 */
watch(showSettingPanel, (visible) => {
  if (visible) {
    return;
  }

  window.setTimeout(() => {
    const active = document.activeElement as HTMLElement | null;
    const focusLeftBehind =
      !active || active === document.body || !!active.closest('.setting-drawer-container, .arco-drawer');

    if (focusLeftBehind) {
      document.querySelector<HTMLElement>('[data-setting-trigger]')?.focus();
    }
  }, 320);
});

/** 只将用户实际修改的字段交给 store，打开面板或改语言不会触发个人改色。 */
function updateSetting<K extends keyof typeof STYLE_CONFIG>(key: K, value: (typeof STYLE_CONFIG)[K]) {
  formData.value[key] = value;
  if (settingStore[key] !== value) settingStore.updateConfig({ [key]: value });
}

// 站点品牌异步刷新只更新表单展示，不反向标记为个人覆盖。
watch(
  () => settingStore.brandTheme,
  (value: string) => {
    formData.value.brandTheme = value;
  },
);

// 恢复默认配置时同样只写入差异，未变化的品牌色不改变跟随策略。
const handleReset = () => {
  const defaults = { ...STYLE_CONFIG };
  const changes = Object.fromEntries(Object.entries(defaults).filter(([key, value]) => settingStore[key] !== value));
  formData.value = defaults;
  if (Object.keys(changes).length) settingStore.updateConfig(changes);
  Message.success(t('layout.setting.resetSuccess'));
};
const getModeIcon = (mode: string) => {
  if (mode === 'light') {
    return SettingLightIcon;
  }
  if (mode === 'dark') {
    return SettingDarkIcon;
  }
  return SettingAutoIcon;
};

const handleCloseDrawer = () => {
  settingStore.updateConfig({
    showSettingPanel: false,
  });
};

function createLayoutThumbnail(type: string): string {
  const hasSide = type !== 'top';
  const contentX = hasSide ? 32 : 8;
  const contentY = 21;
  const contentWidth = hasSide ? 48 : 72;
  const contentHeight = 19;
  const sideWidth = type === 'mix' ? 18 : 20;
  const side = hasSide
    ? `<rect x="8" y="${contentY}" width="${sideWidth}" height="${contentHeight}" rx="3" fill="${STYLE_CONFIG.brandTheme}" fill-opacity="0.88"/>`
    : '';
  const top = `<rect x="8" y="8" width="72" height="9" rx="3" fill="${STYLE_CONFIG.brandTheme}" fill-opacity="0.18"/>`;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="88" height="48" viewBox="0 0 88 48" fill="none"><rect x="1" y="1" width="86" height="46" rx="8" fill="#F8FAFC" stroke="#DCE6F5"/><rect x="${contentX}" y="${contentY}" width="${contentWidth}" height="${contentHeight}" rx="4" fill="#FFFFFF" stroke="#C8D7EE"/><rect x="${contentX + 7}" y="${contentY + 6}" width="${Math.max(16, contentWidth - 14)}" height="3" rx="1.5" fill="#A8B8D2"/><rect x="${contentX + 7}" y="${contentY + 12}" width="${Math.max(10, contentWidth - 28)}" height="3" rx="1.5" fill="#D2DCEE"/>${side}${top}</svg>`;

  return `data:image/svg+xml,${encodeURIComponent(svg)}`;
}

const getThumbnailUrl = (name: string): string => {
  return LAYOUT_THUMBNAILS[name] || LAYOUT_THUMBNAILS.side;
};
</script>
<!-- 抽屉使用独立类名，确保传送后的主题与控件样式仍能生效。 -->
<!-- eslint-disable-next-line vue-scoped-css/enforce-style-type -->
<style lang="less">
.setting-drawer-container {
  .setting-group-title {
    margin: 24px 0 16px;
    color: var(--color-text-1);
    font-size: 14px;
    font-weight: 500;
  }
  .setting-group-title:first-child {
    margin-top: 0;
  }
  .setting-options,
  .setting-language-radio {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 20px;
  }
  .setting-language-radio .arco-radio-button {
    flex: 0 0 auto;
    height: auto;
    white-space: nowrap;
  }
  .setting-mode-option .arco-radio-button-content {
    display: grid;
    justify-items: center;
    gap: 8px;
    padding: 8px;
  }
  .setting-mode-option svg {
    width: 48px;
    height: 32px;
  }
  .setting-colors {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 12px;
  }
  .setting-layout-color-group {
    padding: 6px;
    height: auto;
  }
  .setting-layout-color-group .arco-radio-button-content {
    display: flex;
  }
  .setting-theme-follow {
    margin: 0 0 20px;
    color: var(--color-text-2);
    font-size: 12px;
    line-height: 20px;
  }
  .setting-info {
    text-align: right;
  }
}
</style>
