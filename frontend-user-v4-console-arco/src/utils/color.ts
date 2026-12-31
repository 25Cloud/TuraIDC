import { generate, getRgbStr } from '@arco-design/color';

import type { TColorToken } from '@/config/color';
import { DEFAULT_BRAND_COLOR } from '@/config/color';
import type { ModeType } from '@/types/interface';

/** 品牌色严格归一，避免配置值进入样式时产生选择器或声明注入。 */
export function normalizeHexColor(value?: string): string {
  const raw = (value || '').trim();
  if (/^#[0-9a-f]{3}$/i.test(raw)) {
    return `#${raw
      .slice(1)
      .split('')
      .map((char) => `${char}${char}`)
      .join('')}`.toLowerCase();
  }
  return /^#[0-9a-f]{6}$/i.test(raw) ? raw.toLowerCase() : '';
}

/** 图表沿用当前品牌色，使用 Arco 同源色阶。 */
export function getColorFromTheme(): string[] {
  const brand = normalizeHexColor(document.documentElement.getAttribute('theme-color') || '') || DEFAULT_BRAND_COLOR;
  return generate(brand, { list: true, dark: document.body.getAttribute('arco-theme') === 'dark' }).slice(1, 9);
}

export function getChartListColor(): string[] {
  return getColorFromTheme();
}

/** Arco 的颜色变量保存 RGB 三元组，不直接写入十六进制字符串。 */
export function generateColorMap(theme: string, mode: ModeType): TColorToken {
  const palette = generate(theme, { list: true, dark: mode === 'dark' });
  if (mode === 'light' && theme === DEFAULT_BRAND_COLOR) {
    // 保持普通按钮和导航的悬停色一致。
    palette[4] = '#266fe8';
  }
  return Object.fromEntries(palette.map((color, index) => [`--primary-${index + 1}`, getRgbStr(color)]));
}

/** 单一节点幂等更新，切换主题不累积动态样式。 */
export function insertThemeStylesheet(colorMap: TColorToken): void {
  const id = 'turaidc-console-arco-brand-theme';
  let stylesheet = document.getElementById(id) as HTMLStyleElement | null;
  if (!stylesheet) {
    stylesheet = document.createElement('style');
    stylesheet.id = id;
    document.head.appendChild(stylesheet);
  }
  stylesheet.textContent = `body,body[arco-theme='dark']{${Object.entries(colorMap)
    .map(([key, value]) => `${key}:${value};`)
    .join('')}}`;
}
