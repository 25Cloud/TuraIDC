import { buildColorGradation } from '@turaidc/shared/color/gradation';
import { defineStore } from 'pinia';

import type { TColorSeries } from '@/config/color';
import { DARK_CHART_COLORS, LIGHT_CHART_COLORS } from '@/config/color';
import STYLE_CONFIG from '@/config/style';
import { store } from '@/store';
import type { ModeType } from '@/types/interface';
import { generateColorMap, insertRadiusVariables, insertThemeStylesheet, normalizeHexColor } from '@/utils/color';

const state: Record<string, any> = {
  ...STYLE_CONFIG,
  showSettingPanel: false,
  isMobileSidebarVisible: false,
  colorList: {} as TColorSeries,
  chartColors: LIGHT_CHART_COLORS,
  /**
   * 后台「站点基础设置」下发的品牌主色与圆角（system.brand_* → basic.brand_*）。
   *
   * 与 brandTheme 的关系：brandTheme 是「实际生效值」，用户手动改过就以它为准；
   * 没改过时跟随站点色。本字段只保存来源，供「跟随站点」重置使用。
   */
  siteBrandColor: '',
  siteBrandRadius: '',
  /** 用户是否手动改过品牌色；为 false 时站点色变化会实时生效 */
  brandThemeOverridden: false,
};

export type TState = typeof state;
export type TStateKey = keyof typeof state;

export const useSettingStore = defineStore('setting', {
  state: () => state,
  getters: {
    showSidebar: (state) => state.layout !== 'top',
    showSidebarLogo: (state) => state.layout === 'side',
    showHeaderLogo: (state) => state.layout !== 'side',
    displayMode: (state): ModeType => {
      if (state.mode === 'auto') {
        const media = window.matchMedia('(prefers-color-scheme:dark)');
        if (media.matches) {
          return 'dark';
        }
        return 'light';
      }
      return state.mode as ModeType;
    },
    displaySideMode(state: TState): ModeType {
      // 侧边栏跟随主主题模式：浅色主题 → 浅色侧边栏；深色主题 → 深色侧边栏。
      // 若 sideMode 被显式配置为深色，则侧边栏独立使用深色（保留独立配色能力）。
      const explicitSideMode = state.sideMode as ModeType;
      if (explicitSideMode === 'dark') {
        return 'dark';
      }
      // displayMode 是 getter 而非 state 字段，必须通过 this 访问。
      return this.displayMode;
    },
  },
  actions: {
    async changeMode(mode: ModeType | 'auto') {
      let theme = mode;

      if (mode === 'auto') {
        theme = this.getMediaColor();
        // auto 模式：监听系统主题变化，切回其他模式时移除监听。
        watchSystemTheme();
      } else {
        unwatchSystemTheme();
      }

      const isDarkMode = theme === 'dark';

      document.documentElement.setAttribute('theme-mode', isDarkMode ? 'dark' : '');

      this.chartColors = isDarkMode ? DARK_CHART_COLORS : LIGHT_CHART_COLORS;

      // 模式/跟随系统变化后重放品牌主题色：品牌色阶分浅/深两套动态样式且仅按 displayMode 插入，
      // 若不重放，切换模式后品牌色（--td-brand-color-N）会残留旧模式的样式。
      if (this.brandTheme) {
        this.changeBrandTheme(this.brandTheme as string);
      }
    },
    async changeSideMode(mode: ModeType) {
      const isDarkMode = mode === 'dark';

      document.documentElement.setAttribute('side-mode', isDarkMode ? 'dark' : '');
    },
    getMediaColor() {
      const media = window.matchMedia('(prefers-color-scheme:dark)');

      if (media.matches) {
        return 'dark';
      }
      return 'light';
    },
    changeBrandTheme(brandTheme: string) {
      const mode = this.displayMode;
      // 以主题色加显示模式作为键
      const colorKey = `${brandTheme}[${mode}]`;
      let colorMap = this.colorList[colorKey];
      // 持久化的色阶可能来自新增 surface 令牌之前，缺字段就重算
      if (!colorMap?.['--td-brand-color-surface']) {
        // 色阶由 shared/color/gradation 计算：与 tvision-color 的 getColorGradations 输出逐档一致，
        // 但不再把 @babel/runtime-corejs3 → core-js-pure（约 358 个模块）拖进首屏。
        const { colors: newPalette, primary: brandColorIndex } = buildColorGradation(brandTheme, 10);
        colorMap = generateColorMap(brandTheme, newPalette, mode, brandColorIndex);
        this.colorList[colorKey] = colorMap;
      }
      // TODO 需要解决不停切换时有反复插入 style 的问题
      insertThemeStylesheet(brandTheme, colorMap, mode);
      document.documentElement.setAttribute('theme-color', brandTheme);
    },
    /**
     * 应用后台下发的站点品牌色与圆角。
     *
     * 品牌色：用户手动改过（brandThemeOverridden）时不覆盖，保留个性化；
     * 未改过则跟随站点，换了后台配置刷新即生效。圆角没有用户覆盖入口，直接跟随站点。
     */
    applySiteBrandTokens(tokens: { color?: string; radius?: string }) {
      const color = normalizeHexColor(tokens.color);
      if (color) {
        this.siteBrandColor = color;
        if (!this.brandThemeOverridden) {
          this.brandTheme = color;
          this.changeBrandTheme(color);
        }
      }

      const radius = Number.parseInt(tokens.radius || '', 10);
      if (Number.isFinite(radius) && radius >= 0 && radius <= 24) {
        this.siteBrandRadius = String(radius);
        insertRadiusVariables(radius);
      }
    },

    /** 设置面板里的「跟随站点」：丢掉用户改色，回到后台下发的品牌色 */
    resetBrandThemeToSite() {
      this.brandThemeOverridden = false;
      if (!this.siteBrandColor) return;
      this.brandTheme = this.siteBrandColor;
      this.changeBrandTheme(this.siteBrandColor);
    },

    updateConfig(payload: Partial<TState>) {
      for (const key in payload) {
        if (payload[key as TStateKey] !== undefined) {
          this[key as TStateKey] = payload[key as TStateKey];
        }
        if (key === 'mode') {
          this.changeMode(payload[key] as ModeType);
        }
        if (key === 'sideMode') {
          this.changeSideMode(payload[key] as ModeType);
        }
        if (key === 'brandTheme') {
          // 用户主动改色即视为个性化选择，此后不再被后台站点色覆盖
          this.brandThemeOverridden = true;
          this.changeBrandTheme(payload[key]);
        }
      }
    },
  },
  persist: {
    pick: [
      ...Object.keys(STYLE_CONFIG),
      'colorList',
      'chartColors',
      'siteBrandColor',
      'siteBrandRadius',
      'brandThemeOverridden',
    ],
  },
});

export function getSettingStore() {
  return useSettingStore(store);
}

// auto 模式系统主题监听：模块级变量，不参与持久化。
let systemThemeMedia: MediaQueryList | null = null;
let systemThemeHandler: ((event: MediaQueryListEvent) => void) | null = null;

function watchSystemTheme(): void {
  if (typeof window === 'undefined' || !window.matchMedia) {
    return;
  }
  if (systemThemeMedia && systemThemeHandler) {
    return; // 已监听，避免重复挂载
  }
  systemThemeMedia = window.matchMedia('(prefers-color-scheme:dark)');
  systemThemeHandler = () => {
    // 仅当仍处于 auto 模式时跟随系统主题变化。
    if (getSettingStore().mode === 'auto') {
      getSettingStore().changeMode('auto');
    }
  };
  if (typeof systemThemeMedia.addEventListener === 'function') {
    systemThemeMedia.addEventListener('change', systemThemeHandler);
  } else {
    // 旧浏览器兼容
    systemThemeMedia.addListener(systemThemeHandler);
  }
}

function unwatchSystemTheme(): void {
  if (systemThemeMedia && systemThemeHandler) {
    if (typeof systemThemeMedia.removeEventListener === 'function') {
      systemThemeMedia.removeEventListener('change', systemThemeHandler);
    } else {
      systemThemeMedia.removeListener(systemThemeHandler);
    }
    systemThemeMedia = null;
    systemThemeHandler = null;
  }
}
