<template>
  <t-drawer
    v-model:visible="showSettingPanel"
    size="408px"
    :footer="false"
    :header="t('layout.setting.title')"
    :close-btn="true"
    class="setting-drawer-container"
    @close-btn-click="handleCloseDrawer"
  >
    <div class="setting-container">
      <t-form :data="formData" label-align="left">
        <div class="setting-group-title">{{ t('layout.setting.theme.mode') }}</div>
        <t-radio-group v-model="formData.mode">
          <div v-for="(item, index) in MODE_OPTIONS" :key="index" class="setting-layout-drawer">
            <div>
              <t-radio-button :key="index" :value="item.type"
                ><component :is="getModeIcon(item.type)"
              /></t-radio-button>
              <p :style="{ textAlign: 'center', marginTop: '8px' }">{{ item.text }}</p>
            </div>
          </div>
        </t-radio-group>
        <div class="setting-group-title">{{ t('layout.setting.language') }}</div>
        <t-radio-group
          :value="locale"
          class="setting-language-radio"
          variant="default-filled"
          @change="handleLanguageChange"
        >
          <t-radio-button v-for="item in languageList" :key="String(item.value)" :value="String(item.value)">
            {{ item.content }}
          </t-radio-button>
        </t-radio-group>

        <div class="setting-group-title">{{ t('layout.setting.theme.color') }}</div>
        <t-radio-group v-model="formData.brandTheme">
          <div v-for="(item, index) in DEFAULT_COLOR_OPTIONS" :key="index" class="setting-layout-drawer">
            <t-radio-button :key="index" :value="item" class="setting-layout-color-group">
              <color-container :value="item" />
            </t-radio-button>
          </div>
          <div class="setting-layout-drawer">
            <t-popup
              destroy-on-close
              expand-animation
              placement="bottom-right"
              trigger="click"
              :visible="isColoPickerDisplay"
              :overlay-style="{ padding: 0 }"
              @visible-change="onPopupVisibleChange"
            >
              <template #content>
                <t-color-picker-panel
                  :on-change="changeColor"
                  :color-modes="['monochrome']"
                  format="HEX"
                  :swatch-colors="[]"
                />
              </template>
              <t-radio-button :value="dynamicColor" class="setting-layout-color-group dynamic-color-btn">
                <color-container :value="dynamicColor" />
              </t-radio-button>
            </t-popup>
          </div>
        </t-radio-group>
        <p v-if="brandThemeOverridden" class="setting-theme-follow">
          {{ t('layout.setting.theme.followSiteHint') }}
          <t-link theme="primary" hover="color" @click="resetBrandThemeToSite">
            {{ t('layout.setting.theme.followSite') }}
          </t-link>
        </p>
        <div class="setting-group-title">{{ t('layout.setting.navigationLayout') }}</div>
        <t-radio-group v-model="formData.layout">
          <div v-for="(item, index) in LAYOUT_OPTION" :key="index" class="setting-layout-drawer">
            <t-radio-button :key="index" :value="item">
              <thumbnail :src="getThumbnailUrl(item)" />
            </t-radio-button>
          </div>
        </t-radio-group>

        <t-form-item
          v-show="formData.layout === 'side'"
          :label="t('layout.setting.fixedSidebar')"
          name="isSidebarFixed"
        >
          <t-switch v-model="formData.isSidebarFixed" />
        </t-form-item>

        <div class="setting-group-title">{{ t('layout.setting.displaySwitch.title') }}</div>
        <t-form-item :label="t('layout.setting.sideMode')" name="sideMode">
          <t-radio-group v-model="formData.sideMode" class="side-mode-radio">
            <t-radio-button key="light" value="light" :label="t('layout.setting.theme.options.light')" />
            <t-radio-button key="dark" value="dark" :label="t('layout.setting.theme.options.dark')" />
          </t-radio-group>
        </t-form-item>
        <t-form-item
          v-show="formData.layout === 'side'"
          :label="t('layout.setting.displaySwitch.showHeader')"
          name="showHeader"
        >
          <t-switch v-model="formData.showHeader" />
        </t-form-item>
        <t-form-item :label="t('layout.setting.displaySwitch.showBreadcrumb')" name="showBreadcrumb">
          <t-switch v-model="formData.showBreadcrumb" />
        </t-form-item>
        <t-form-item :label="t('layout.setting.displaySwitch.useTagTabs')" name="isUseTabsRouter">
          <t-switch v-model="formData.isUseTabsRouter"></t-switch>
        </t-form-item>
        <t-form-item :label="t('layout.setting.displaySwitch.menuAutoCollapsed')" name="menuAutoCollapsed">
          <t-switch v-model="formData.menuAutoCollapsed"></t-switch>
        </t-form-item>
      </t-form>
      <div class="setting-info">
        <t-button theme="default" variant="outline" @click="handleReset">
          <template #icon><refresh-icon /></template>
          {{ t('layout.setting.reset') }}
        </t-button>
      </div>
    </div>
  </t-drawer>
</template>
<script setup lang="ts">
import { RefreshIcon } from 'tdesign-icons-vue-next';
import type { PopupVisibleChangeContext } from 'tdesign-vue-next';
import { MessagePlugin } from 'tdesign-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch, watchEffect } from 'vue';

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

const settingStore = useSettingStore();
const { changeLocale, localeSwitching, locale } = useLocale();

// 语言包按需加载：加载失败保持当前语言并提示，切换期间忽略其它切换请求。
async function handleLanguageChange(value: unknown) {
  const applied = await changeLocale(String(value));
  if (!applied && !localeSwitching.value) {
    MessagePlugin.warning(t('common.localeLoadFailed'));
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
  const styleConfig = STYLE_CONFIG;
  for (const key in styleConfig) {
    if (Object.hasOwn(styleConfig, key)) {
      (styleConfig[key as keyof typeof STYLE_CONFIG] as any) = settingStore[key as keyof typeof STYLE_CONFIG];
    }
  }

  return styleConfig;
};

const dynamicColor = computed(() => {
  const isDynamic = DEFAULT_COLOR_OPTIONS.includes(formData.value.brandTheme);
  return isDynamic ? formData.value.brandTheme : '';
});
const formData = ref({ ...initStyleConfig() });
const isColoPickerDisplay = ref(false);

// 用户手动改过品牌色才显示「恢复站点色」入口；没改过时界面本身就是站点色
const brandThemeOverridden = computed(() => settingStore.brandThemeOverridden === true);

function resetBrandThemeToSite() {
  settingStore.resetBrandThemeToSite();
  // 同步抽屉内的表单快照，否则下面的 watchEffect 会把改色前的旧值又写回 store
  formData.value.brandTheme = settingStore.brandTheme;
}

// 打开设置抽屉前从 store 刷新表单快照：用户在个人设置等处改了主题后，
// 若沿用初始化时的旧 formData，watchEffect 会在打开抽屉时把旧值写回 store，撤销用户的选择。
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
  formData.value.brandTheme = hex;
};

/**
 * 抽屉关闭后把焦点还给页头的齿轮按钮。
 *
 * TDesign 抽屉关闭时焦点会落在抽屉容器上（已关闭、被移出屏外），下一次 Tab 只能从页头重来，
 * 等于丢了位置。必须等关闭动画走完再还焦点，否则 TDesign 的 focus-lock 会把焦点拉回抽屉。
 */
watch(showSettingPanel, (visible) => {
  if (visible) {
    return;
  }

  window.setTimeout(() => {
    const active = document.activeElement as HTMLElement | null;
    const focusLeftBehind = !active || active === document.body || !!active.closest('.setting-drawer-container');

    if (focusLeftBehind) {
      document.querySelector<HTMLElement>('[data-setting-trigger]')?.focus();
    }
  }, 320);
});

const handleDynamicColorClick = () => {
  isColoPickerDisplay.value = true;
};

onMounted(() => {
  document.querySelector('.dynamic-color-btn')?.addEventListener('click', handleDynamicColorClick);
});

onBeforeUnmount(() => {
  document.querySelector('.dynamic-color-btn')?.removeEventListener('click', handleDynamicColorClick);
});

const onPopupVisibleChange = (visible: boolean, context: PopupVisibleChangeContext) => {
  if (!visible && context.trigger === 'document') {
    isColoPickerDisplay.value = visible;
  }
};

// 重置为默认：用 STYLE_CONFIG 覆盖表单，watchEffect 面板打开时会写回 store。
// 面板必定处于打开状态（入口是 Header 齿轮按钮），会触发 changeMode/changeBrandTheme。
const handleReset = () => {
  formData.value = { ...STYLE_CONFIG };
  isColoPickerDisplay.value = false;
  MessagePlugin.success(t('layout.setting.resetSuccess'));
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
  const hasTop = type !== 'side';
  const contentX = hasSide ? 32 : 8;
  const contentY = hasTop ? 21 : 8;
  const contentWidth = hasSide ? 48 : 72;
  const contentHeight = hasTop ? 19 : 32;
  const sideWidth = type === 'mix' ? 18 : 20;
  const side = hasSide
    ? `<rect x="8" y="8" width="${sideWidth}" height="32" rx="3" fill="#165DFF" fill-opacity="0.88"/>`
    : '';
  const top = hasTop ? '<rect x="8" y="8" width="72" height="9" rx="3" fill="#165DFF" fill-opacity="0.18"/>' : '';
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="88" height="48" viewBox="0 0 88 48" fill="none"><rect x="1" y="1" width="86" height="46" rx="8" fill="#F8FAFC" stroke="#DCE6F5"/><rect x="${contentX}" y="${contentY}" width="${contentWidth}" height="${contentHeight}" rx="4" fill="#FFFFFF" stroke="#C8D7EE"/><rect x="${contentX + 7}" y="${contentY + 6}" width="${Math.max(16, contentWidth - 14)}" height="3" rx="1.5" fill="#A8B8D2"/><rect x="${contentX + 7}" y="${contentY + 12}" width="${Math.max(10, contentWidth - 28)}" height="3" rx="1.5" fill="#D2DCEE"/>${side}${top}</svg>`;

  return `data:image/svg+xml,${encodeURIComponent(svg)}`;
}

const getThumbnailUrl = (name: string): string => {
  return LAYOUT_THUMBNAILS[name] || LAYOUT_THUMBNAILS.side;
};

watchEffect(() => {
  // 仅设置面板打开时把表单同步到 store；面板关闭时不写 store，
  // 避免常驻 watchEffect 在用户切换主题后把 mode 重置回表单旧值。
  if (formData.value.brandTheme && settingStore.showSettingPanel) {
    settingStore.updateConfig(formData.value);
  }
});
</script>
<!-- teleport导致drawer 内 scoped样式问题无法生效 先规避下 -->
<!-- eslint-disable-next-line vue-scoped-css/enforce-style-type -->
<style lang="less">
.tdesign-setting {
  z-index: 100;
  position: fixed;
  bottom: 200px;
  right: 0;
  height: 40px;
  width: 40px;
  border-radius: 20px 0 0 20px;
  transition: all 0.3s;

  .t-icon {
    margin-left: 8px;
  }

  .tdesign-setting-text {
    font-size: 12px;
    display: none;
  }

  &:hover {
    width: 96px;

    .tdesign-setting-text {
      display: inline-block;
    }
  }
}

.setting-layout-color-group {
  display: inline-flex;
  justify-content: center;
  align-items: center;
  border-radius: 50% !important;
  padding: 6px !important;
  border: 2px solid transparent !important;

  > .t-radio-button__label {
    display: inline-flex;
  }
}

.tdesign-setting-close {
  position: fixed;
  bottom: 200px;
  right: 300px;
}

.setting-group-title {
  font-size: 14px;
  line-height: 22px;
  margin: 32px 0 24px;
  text-align: left;
  font-family: 'PingFang SC', var(--td-font-family);
  font-style: normal;
  font-weight: 500;
  color: var(--td-text-color-primary);
}

.setting-theme-follow {
  margin: 12px 0 0;
  font-size: 12px;
  line-height: 20px;
  text-align: left;
  color: var(--td-text-color-secondary);
}

.setting-link {
  cursor: pointer;
  color: var(--td-brand-color);
  margin-bottom: 8px;
}

.setting-info {
  position: absolute;
  padding: 24px;
  bottom: 0;
  left: 0;
  line-height: 20px;
  font-size: 12px;
  text-align: center;
  color: var(--td-text-color-placeholder);
  width: 100%;
  background: var(--td-bg-color-container);
}

.setting-drawer-container {
  .setting-container {
    padding-bottom: 100px;
  }

  .t-radio-group.t-size-m {
    min-height: 32px;
    width: 100%;
    justify-content: space-between;
    align-items: center;

    &.side-mode-radio {
      justify-content: end;
    }
  }

  .t-radio-group.t-size-m .t-radio-button {
    height: auto;
  }

  .setting-layout-drawer {
    display: flex;
    flex-direction: column;
    align-items: center;
    margin-bottom: 16px;

    .t-radio-button {
      display: inline-flex;
      max-height: 78px;
      padding: 8px;
      border-radius: var(--td-radius-default);
      border: 2px solid var(--td-component-border);

      > .t-radio-button__label {
        display: inline-flex;
      }
    }

    .t-is-checked {
      border: 2px solid var(--td-brand-color) !important;
    }

    .t-form__controls-content {
      justify-content: end;
    }
  }

  .t-form__controls-content {
    justify-content: end;
  }
}

.setting-route-theme {
  .t-form__label {
    min-width: 310px !important;
    color: var(--td-text-color-secondary);
  }
}

.setting-color-theme {
  .setting-layout-drawer {
    .t-radio-button {
      height: 32px;
    }

    &:last-child {
      margin-right: 0;
    }
  }
}

/*
 * 语言切换单独排布。
 *
 * 面板里所有 .t-radio-group 都被设成 width:100% + justify-content:space-between
 * （为「主题模式」那组两个按钮贴两端设计的）。语言这栏现在是四个选项，其中还有
 * 「繁體中文（香港）」「English」这种长标签，被 space-between 摊开后互相挤压、
 * 换行错位——看着像样式崩了。这里改成左对齐、按内容宽度自然换行。
 */
.setting-drawer-container .t-radio-group.setting-language-radio {
  flex-wrap: wrap;
  gap: 8px;
  justify-content: flex-start;

  .t-radio-button {
    flex: 0 0 auto;
    width: auto;
    height: auto;
    white-space: nowrap;
  }
}
</style>
