export type TColorToken = Record<string, string>;
export type TColorSeries = Record<string, TColorToken>;

// 图表中性色按明暗模式配置，系列颜色由 Arco 品牌色阶生成。
export const LIGHT_CHART_COLORS = {
  textColor: 'rgba(0, 0, 0, 0.9)',
  placeholderColor: 'rgba(0, 0, 0, 0.35)',
  borderColor: '#dcdcdc',
  containerColor: '#fff',
};

export const DARK_CHART_COLORS = {
  textColor: 'rgba(255, 255, 255, 0.9)',
  placeholderColor: 'rgba(255, 255, 255, 0.35)',
  borderColor: '#5e5e5e',
  containerColor: '#242424',
};

export type TChartColor = typeof LIGHT_CHART_COLORS;

export const DEFAULT_BRAND_COLOR = '#0052d9';

export const DEFAULT_COLOR_OPTIONS = [
  DEFAULT_BRAND_COLOR.toUpperCase(),
  '#0594FA',
  '#00A870',
  '#EBB105',
  '#ED7B2F',
  '#E34D59',
  '#ED49B4',
  '#834EC2',
];
