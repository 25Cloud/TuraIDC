import type * as echarts from 'echarts/core';
import { trim } from 'lodash-es';
import { Color } from 'tvision-color';

import type { TColorToken } from '@/config/color';
import type { ModeType } from '@/types/interface';

/**
 * 依据主题类型获取颜色
 *
 * @export
 * @returns {Array<string>} themeColorList
 */
export function getColorFromTheme(): Array<string> {
  const theme = trim(getComputedStyle(document.documentElement).getPropertyValue('--td-brand-color'));
  const themeColorList = Color.getRandomPalette({
    color: theme,
    colorGamut: 'bright',
    number: 8,
  });

  return themeColorList;
}

/** 图表颜色 */
export function getChartListColor(): Array<string> {
  return getColorFromTheme();
}

/**
 * 更改图表主题颜色
 *
 * @export
 * @param {Array<string>} chartsList
 */
export function changeChartsTheme(chartsList: echarts.EChartsType[]): void {
  if (chartsList && chartsList.length) {
    const chartChangeColor = getChartListColor();

    for (let index = 0; index < chartsList.length; index++) {
      const elementChart = chartsList[index];

      if (elementChart) {
        const optionVal = elementChart.getOption();

        // 更改主题颜色
        optionVal.color = chartChangeColor;

        elementChart.setOption(optionVal, true);
      }
    }
  }
}

/** WCAG 2.1 相对亮度（十六进制 RGB） */
function relativeLuminance(hex: string): number {
  const value = hex.replace('#', '').slice(0, 6);
  const channels = [0, 2, 4].map((offset) => Number.parseInt(value.slice(offset, offset + 2), 16) / 255);
  const [r, g, b] = channels.map((channel) =>
    channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4,
  );
  return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

/** 与白色背景的对比度 */
function contrastOnWhite(hex: string): number {
  const luminance = relativeLuminance(hex);
  return 1.05 / (luminance + 0.05);
}

/** AA 正文对比度门槛 */
const MIN_TEXT_CONTRAST = 4.5;

/**
 * 选一个可作正文色的品牌色。
 *
 * 品牌色在全站既当背景也当文字（文字按钮、链接、选中 tab、描边），浅色模式下都压在白底上。
 * tvision-color 生成的色阶第 6 档比站点品牌色更浅（#165dff → #326bff，白底 4.48 < AA 的 4.5），
 * 曾造成两端 200+ 个 color-contrast 违规。因此优先直接用站点品牌色本身；
 * 站点选的色太浅时（如浅蓝、浅黄）再沿色阶向深色方向找第一个达标的档位。
 */
function pickAccessibleBrandColor(theme: string, colorPalette: Array<string>, brandColorIdx: number): string {
  if (contrastOnWhite(theme) >= MIN_TEXT_CONTRAST) {
    return theme;
  }

  for (let index = brandColorIdx; index < colorPalette.length; index += 1) {
    if (contrastOnWhite(colorPalette[index]) >= MIN_TEXT_CONTRAST) {
      return colorPalette[index];
    }
  }

  return colorPalette[colorPalette.length - 1];
}

/**
 * 深色模式实底品牌色（白字压品牌底的按钮、选中菜单项）。
 *
 * 深色下 `--td-brand-color` 取的是偏亮的档位（要在深底上做文字），白字压上去只有 3.1:1
 * （#165dff 的深色档 #678cff，axe color-contrast 实测）。所以实底单独挑一档：
 * 从偏亮档位向深色方向找第一个「白字对比度 ≥ 4.5」的档位。
 */
function pickAccessibleBrandSurface(colorPalette: Array<string>, brandColorIdx: number): string {
  for (let index = brandColorIdx - 1; index >= 0; index -= 1) {
    if (contrastOnWhite(colorPalette[index]) >= MIN_TEXT_CONTRAST) {
      return colorPalette[index];
    }
  }

  return colorPalette[0];
}

/** 深色模式里最亮的一块「有文字的容器面」（灰 -11 #262f3e），品牌文字要在它上面也 ≥4.5 */
const DARK_TEXT_SURFACE = '#262f3e';

/** 任意两色的对比度 */
function contrastBetween(hexA: string, hexB: string): number {
  const a = relativeLuminance(hexA);
  const b = relativeLuminance(hexB);
  const [lighter, darker] = a > b ? [a, b] : [b, a];
  return (lighter + 0.05) / (darker + 0.05);
}

/**
 * 深色模式品牌文字色。
 *
 * 深色色阶第 5 档（#165dff → #678cff）压在 #262f3e 这类稍亮的深色面上只有 3.93:1
 * （品牌色文字，axe color-contrast 实测）。沿色阶向更亮的方向找第一个在深色面上达标的档位。
 */
function pickAccessibleBrandTextOnDark(colorPalette: Array<string>, brandColorIdx: number): string {
  for (let index = brandColorIdx; index < colorPalette.length; index += 1) {
    const color = colorPalette[index];

    // 第 1 档是带透明度的「浅底」，不能当文字色
    if (color.length === 7 && contrastBetween(color, DARK_TEXT_SURFACE) >= MIN_TEXT_CONTRAST) {
      return color;
    }
  }

  return colorPalette[colorPalette.length - 1];
}

/**
 * 根据当前主题色、模式等情景 计算最后生成的色阶
 */
export function generateColorMap(theme: string, colorPalette: Array<string>, mode: ModeType, brandColorIdx: number) {
  const isDarkMode = mode === 'dark';

  if (isDarkMode) {
    colorPalette.reverse().map((color) => {
      const [h, s, l] = Color.colorTransform(color, 'hex', 'hsl');
      return Color.colorTransform([h, Number(s) - 4, l], 'hsl', 'hex');
    });
    brandColorIdx = 5;
    colorPalette[0] = `${colorPalette[brandColorIdx]}20`;
  }

  const colorMap: TColorToken = {
    '--td-brand-color': isDarkMode
      ? pickAccessibleBrandTextOnDark(colorPalette, brandColorIdx)
      : pickAccessibleBrandColor(theme, colorPalette, brandColorIdx), // 主题色
    // 实底填充色：浅色与文字色同值；深色下另挑一档能承载白字的深色档
    '--td-brand-color-surface': isDarkMode
      ? pickAccessibleBrandSurface(colorPalette, brandColorIdx)
      : pickAccessibleBrandColor(theme, colorPalette, brandColorIdx),
    '--td-brand-color-1': colorPalette[0], // light
    '--td-brand-color-2': colorPalette[1], // focus
    '--td-brand-color-3': colorPalette[2], // disabled
    '--td-brand-color-4': colorPalette[3],
    '--td-brand-color-5': colorPalette[4],
    '--td-brand-color-6': colorPalette[5],
    '--td-brand-color-7': brandColorIdx > 0 ? colorPalette[brandColorIdx - 1] : theme, // hover
    '--td-brand-color-8': colorPalette[brandColorIdx], // 主题色
    '--td-brand-color-9': brandColorIdx > 8 ? theme : colorPalette[brandColorIdx + 1], // click
    '--td-brand-color-10': colorPalette[9],
  };
  return colorMap;
}

/**
 * 将生成的样式嵌入头部
 */
export function insertThemeStylesheet(theme: string, colorMap: TColorToken, mode: ModeType) {
  const isDarkMode = mode === 'dark';
  const root = !isDarkMode ? `:root[theme-color='${theme}']` : `:root[theme-color='${theme}'][theme-mode='dark']`;

  const styleSheet = document.createElement('style');
  styleSheet.type = 'text/css';
  styleSheet.textContent = `${root}{
    --td-brand-color: ${colorMap['--td-brand-color']};
    --td-brand-color-surface: ${colorMap['--td-brand-color-surface']};
    --td-brand-color-1: ${colorMap['--td-brand-color-1']};
    --td-brand-color-2: ${colorMap['--td-brand-color-2']};
    --td-brand-color-3: ${colorMap['--td-brand-color-3']};
    --td-brand-color-4: ${colorMap['--td-brand-color-4']};
    --td-brand-color-5: ${colorMap['--td-brand-color-5']};
    --td-brand-color-6: ${colorMap['--td-brand-color-6']};
    --td-brand-color-7: ${colorMap['--td-brand-color-7']};
    --td-brand-color-8: ${colorMap['--td-brand-color-8']};
    --td-brand-color-9: ${colorMap['--td-brand-color-9']};
    --td-brand-color-10: ${colorMap['--td-brand-color-10']};
  }`;

  document.head.appendChild(styleSheet);
}

/**
 * 规范化后台下发的品牌色：只接受严格十六进制，三位展开成六位并统一小写。
 *
 * 与后端 SiteConfigPayload::normalizeColor 口径一致——该值会被写进
 * :root[theme-color='...'] 选择器，放行宽松格式等于放开 CSS 选择器注入。
 */
export function normalizeHexColor(value?: string): string {
  const raw = (value || '').trim();

  if (/^#[0-9a-f]{3}$/i.test(raw)) {
    const hex = raw.slice(1);
    return `#${hex[0]}${hex[0]}${hex[1]}${hex[1]}${hex[2]}${hex[2]}`.toLowerCase();
  }

  if (/^#[0-9a-f]{6}$/i.test(raw)) {
    return raw.toLowerCase();
  }

  return '';
}

/**
 * 把圆角基数写进 :root 的行内样式。
 *
 * 用行内样式而不是再插一个 <style>：圆角没有浅深两套，也不参与色阶缓存，
 * 行内属性天然幂等，重复设置不会像 insertThemeStylesheet 那样不断堆 style 元素。
 */
export function insertRadiusVariables(radius: number) {
  const small = Math.round(radius / 2);
  const large = Math.round(radius * 1.5);
  const root = document.documentElement;

  root.style.setProperty('--td-radius-small', `${small}px`);
  root.style.setProperty('--td-radius-default', `${small}px`);
  root.style.setProperty('--td-radius-medium', `${radius}px`);
  root.style.setProperty('--td-radius-large', `${large}px`);
}
