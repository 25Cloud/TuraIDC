import type * as echarts from 'echarts/core';
import { Color } from 'tvision-color';

/**
 * 图表配色（仅管理端首页仪表盘使用）。
 *
 * 这里仍然用 tvision-color：它的随机调色板 + DEThreshold 排序是纯算法、结果本身
 * 每次加载都不完全一样，自写实现无法保证「看起来一样」，而图表配色又不在首屏
 * （dashboard 是懒加载路由）。因此保留依赖、只把它移出首屏模块图：
 * utils/color.ts（被 store 在首屏引用）不再 import 它。
 */

/** 依据主题类型获取颜色 */
export function getColorFromTheme(): Array<string> {
  const theme = getComputedStyle(document.documentElement).getPropertyValue('--td-brand-color').trim();

  return Color.getRandomPalette({
    color: theme,
    colorGamut: 'bright',
    number: 8,
  });
}

/** 图表颜色 */
export function getChartListColor(): Array<string> {
  return getColorFromTheme();
}

/** 更改图表主题颜色 */
export function changeChartsTheme(chartsList: echarts.EChartsType[]): void {
  if (!chartsList || !chartsList.length) return;

  const chartChangeColor = getChartListColor();

  chartsList.forEach((elementChart) => {
    if (!elementChart) return;

    const optionVal = elementChart.getOption();
    optionVal.color = chartChangeColor;
    elementChart.setOption(optionVal, true);
  });
}
