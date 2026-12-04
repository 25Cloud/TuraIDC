/**
 * 品牌色阶生成（等价替换 tvision-color 的 `Color.getColorGradations`）。
 *
 * 为什么不用 tvision-color：它的 ESM 产物整体依赖 `@babel/runtime-corejs3` →
 * `core-js-pure`（约 358 个模块、55~61KB gzip），而管理端与控制台首屏只需要
 * 「给一个品牌色，产出一条 10 档色阶」这一件事（`store/modules/setting.ts`）。
 * 直接 import 会让整条 core-js 垫片进首屏。
 *
 * 算法与 tvision-color@1.6.0 完全一致（逐色逐档比对 920 个样本，0 差异）：
 * 1. 颜色先转 HCT（Material Color Utilities 的色调/色度空间）；
 * 2. 按 HCT 色相落到 11 个色相带上，每个带有自己的 tone 曲线（cubic-bezier）
 *    与 tone 区间；部分带另有 piecewise 色度偏移，让暗档不至于过饱和；
 * 3. 每档 = Hct(hue, chroma_i, tone_i)，再转回 hex；
 * 4. 用 CIEDE2000 在 Lab 空间找与原始色最接近的一档作为 primary；
 * 5. 原始色自身的 tone 落在该带 tone 区间之外（例如纯白/纯黑的极端档）时，
 *    primary 那一档替换成原始色本身，保证色阶里始终含站点选的颜色。
 *
 * 依赖只有 `@material/material-color-utilities`（Apache-2.0，与 AGPL 兼容，
 * gzip 后约 2KB 量级，因为它只用到 Hct 的转换）。
 */
import { Hct, argbFromHex, hexFromArgb } from '@material/material-color-utilities';

export interface ColorGradation {
  /** 从浅到深的色阶，hex 形式 */
  colors: string[];
  /** 与输入色最接近的那一档下标（暗色模式下会被调用方使用） */
  primary: number;
}

interface Band {
  /** cubic-bezier 的四个控制点，决定 tone 在区间里的分布 */
  bezier: [number, number, number, number];
  /** tone 区间 [最浅, 最深] */
  toneRange: [number, number];
  /** 色度偏移折线：按档位给 HCT 色度加一个与原始色度成比例的偏移 */
  piecewise?: Array<[number, number]>;
  /** 折线偏移的比例基准 */
  piecewiseBase?: number;
}

// 与 tvision-color 的 BANDS 表逐个常量对齐，改动会影响整站品牌色阶。
const BANDS: Record<string, Band> = {
  Blue: { bezier: [0.28, 0.22, 0.86, 0.98], toneRange: [12, 96] },
  Cyan: { bezier: [0.63, 0.58, 0.79, 0.92], toneRange: [13, 96] },
  Green: {
    bezier: [0.85, 0.82, 0.84, 1],
    toneRange: [12, 96],
    piecewise: [
      [0, 0],
      [5, 0],
      [6, -5],
      [7, -7],
      [8, -18],
      [9, -30],
      [10, -40],
    ],
    piecewiseBase: 55,
  },
  Lemon: {
    bezier: [0.62, 0.51, 0.39, 0.82],
    toneRange: [12, 98],
    piecewise: [
      [0, 0],
      [7, 0],
      [8, -10],
      [9, -25],
      [10, -50],
    ],
    piecewiseBase: 73,
  },
  Yellow: { bezier: [0.3, 0.25, 0.5, 0.8], toneRange: [12, 97] },
  Orange: {
    bezier: [0.31, 0.2, 0.7, 0.83],
    toneRange: [13, 96],
    piecewise: [
      [0, 0],
      [6, 0],
      [7, -11],
      [8, -2],
      [9, 0],
      [10, 0],
    ],
    piecewiseBase: 59,
  },
  Red: {
    bezier: [0.31, 0.26, 0.7, 0.83],
    toneRange: [12, 96],
    piecewise: [
      [0, -12],
      [2, -12],
      [3, -11],
      [4, -7],
      [5, -2],
      [6, -6],
      [7, 0],
      [10, 0],
    ],
    piecewiseBase: 72,
  },
  Pink: {
    bezier: [0.55, 0.45, 0.86, 0.99],
    toneRange: [12, 96],
    piecewise: [
      [0, 0],
      [1, 0],
      [2, -12],
      [3, -11],
      [4, -7],
      [5, -2],
      [6, 0],
      [10, 0],
    ],
    piecewiseBase: 75,
  },
  Purple: { bezier: [0.25, 0.13, 0.71, 0.88], toneRange: [10, 96] },
  Lime: {
    bezier: [0.75, 0.68, 0.84, 0.99],
    toneRange: [12, 97],
    piecewise: [
      [0, 0],
      [5, 0],
      [6, -5],
      [7, -7],
      [8, -18],
      [9, -30],
      [10, -40],
    ],
    piecewiseBase: 55,
  },
  Mint: {
    bezier: [0.46, 0.4, 0.84, 0.96],
    toneRange: [13, 97],
    piecewise: [
      [0, 0],
      [5, 0],
      [6, -5],
      [7, -7],
      [8, -18],
      [9, -30],
      [10, -40],
    ],
    piecewiseBase: 55,
  },
};

// 历史色值修正：tvision-color 把 TDesign 早期几个品牌色映射到后来的规范色再算色阶。
// 保留下来是为了不改动既有色阶（老站点保存的品牌色会走到这里）。
const COLOR_ALIASES: Record<string, string> = {
  '#2ba471': '#00a870',
  '#d54941': '#d94941',
  '#43c0c6': '#00c8cf',
  '#8eba36': '#81b305',
  '#00c3c3': '#1fffff',
};

const round3 = (value: number) => Math.round(value * 1000) / 1000;

function bandOf(hue: number): Band {
  const value = hue % 360;

  if (value >= 10 && value < 30) return BANDS.Red;
  if (value >= 30 && value < 60) return BANDS.Orange;
  if (value >= 60 && value < 102) return BANDS.Yellow;
  if (value >= 102 && value < 115) return BANDS.Lemon;
  if (value >= 115 && value < 130) return BANDS.Lime;
  if (value >= 130 && value < 180) return BANDS.Green;
  if (value >= 180 && value < 210) return BANDS.Mint;
  if (value >= 210 && value < 240) return BANDS.Cyan;
  if (value >= 240 && value < 285) return BANDS.Blue;
  if (value >= 285 && value < 325) return BANDS.Purple;

  return BANDS.Pink;
}

/** 标准 cubic-bezier 缓动（与 bezier-easing 的实现同解：牛顿迭代求 x 参数） */
function cubicBezierEasing(x1: number, y1: number, x2: number, y2: number) {
  const factorA = (a1: number, a2: number) => 1 - 3 * a2 + 3 * a1;
  const factorB = (a1: number, a2: number) => 3 * a2 - 6 * a1;
  const factorC = (a1: number) => 3 * a1;
  const calc = (t: number, a1: number, a2: number) =>
    ((factorA(a1, a2) * t + factorB(a1, a2)) * t + factorC(a1)) * t;
  const slope = (t: number, a1: number, a2: number) => 3 * factorA(a1, a2) * t * t + 2 * factorB(a1, a2) * t + factorC(a1);
  const solveX = (x: number) => {
    let t = x;
    for (let i = 0; i < 10; i += 1) {
      const s = slope(t, x1, x2);
      if (s === 0) break;
      t -= (calc(t, x1, x2) - x) / s;
    }
    return t;
  };

  return (x: number) => calc(solveX(x), y1, y2);
}

/** 某条色相带的 tone 序列（从浅到深），count 为档数 */
function tonesOf(band: Band, count: number): number[] {
  const [lightest, darkest] = band.toneRange;
  const ease = cubicBezierEasing(...band.bezier);
  const span = Math.abs(darkest - lightest);
  const stepRatio = 1 / (count - 1);
  const tones: number[] = [];

  for (let index = 0; index < count; index += 1) {
    const offset = ease(index * stepRatio) * span;
    if (lightest + offset > darkest) break;
    tones.unshift(round3(lightest + offset));
  }

  if (!tones.length) {
    const step = (darkest - lightest) / (count - 1);
    for (let tone = lightest; tone <= darkest; tone += step) tones.push(tone);
  }

  return tones;
}

/** 每档的 HCT 色度：piecewise 折线给出与原始色度成比例的偏移 */
function chromasOf(band: Band, chroma: number, count: number): number[] {
  const { piecewise } = band;
  const base = band.piecewiseBase || (piecewise && piecewise[0][1]) || chroma;

  if (!piecewise) return new Array(count).fill(base);

  const segments: Array<{ slope: number; from: number; to: number; base: number }> = [];
  for (let index = 1; index < piecewise.length; index += 1) {
    const [fromX, fromY] = piecewise[index - 1];
    const [toX, toY] = piecewise[index];
    segments.push({ slope: (toY - fromY) / (toX - fromX), from: fromX, to: toX, base: fromY });
  }

  const chromaAt = (index: number) => {
    const position = (10 * Math.min(index, count)) / count;
    const segment = segments.find((item) => item.from <= position && item.to >= position);
    if (!segment) return chroma;

    const offset = segment.base + (position - segment.from) * segment.slope;
    const ratio = chroma / base;

    return Math.min(100, Math.max(0, chroma + offset * ratio));
  };

  const chromas: number[] = [];
  for (let index = 1; index <= count; index += 1) chromas.unshift(round3(chromaAt(index)));

  return chromas;
}

function hexToRgb(hex: string): [number, number, number] {
  const value = hex.replace('#', '').slice(0, 6);

  return [0, 2, 4].map((offset) => Number.parseInt(value.slice(offset, offset + 2), 16)) as [number, number, number];
}

/** sRGB → CIELab（D65 白点，与 chroma-js 的 lab() 同口径） */
function rgbToLab(rgb: [number, number, number]): [number, number, number] {
  const decode = (channel: number) => {
    const value = channel / 255;

    return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
  };
  const [r, g, b] = [decode(rgb[0]), decode(rgb[1]), decode(rgb[2])];
  const x = (0.4124564 * r + 0.3575761 * g + 0.1804375 * b) / 0.95047;
  const y = 0.2126729 * r + 0.7151522 * g + 0.072175 * b;
  const z = (0.0193339 * r + 0.119192 * g + 0.9503041 * b) / 1.08883;
  const pivot = (value: number) => (value > 0.008856452 ? Math.cbrt(value) : value / 0.12841855 + 0.137931034);
  const [fx, fy, fz] = [pivot(x), pivot(y), pivot(z)];
  const lightness = 116 * fy - 16;

  return [lightness < 0 ? 0 : lightness, 500 * (fx - fy), 200 * (fy - fz)];
}

/** CIEDE2000 色差：用来判断哪一档最接近站点选的颜色 */
function colorDifference([l1, a1, b1]: [number, number, number], [l2, a2, b2]: [number, number, number]): number {
  const toRad = Math.PI / 180;
  const toDeg = 180 / Math.PI;
  const chroma1 = Math.hypot(a1, b1);
  const chroma2 = Math.hypot(a2, b2);
  const averageChroma = (chroma1 + chroma2) / 2;
  const adaptation = 0.5 * (1 - Math.sqrt(averageChroma ** 7 / (averageChroma ** 7 + 25 ** 7)));
  const a1p = a1 * (1 + adaptation);
  const a2p = a2 * (1 + adaptation);
  const chroma1p = Math.hypot(a1p, b1);
  const chroma2p = Math.hypot(a2p, b2);
  let hue1p = (Math.atan2(b1, a1p) * toDeg + 360) % 360;
  let hue2p = (Math.atan2(b2, a2p) * toDeg + 360) % 360;
  if (chroma1p === 0) hue1p = 0;
  if (chroma2p === 0) hue2p = 0;

  const deltaLightness = l2 - l1;
  const deltaChroma = chroma2p - chroma1p;
  let deltaHueAngle = 0;
  if (chroma1p * chroma2p !== 0) {
    deltaHueAngle = hue2p - hue1p;
    if (deltaHueAngle > 180) deltaHueAngle -= 360;
    else if (deltaHueAngle < -180) deltaHueAngle += 360;
  }
  const deltaHue = 2 * Math.sqrt(chroma1p * chroma2p) * Math.sin((deltaHueAngle * toRad) / 2);

  const averageLightness = (l1 + l2) / 2;
  const averageChromaP = (chroma1p + chroma2p) / 2;
  let averageHueP = hue1p + hue2p;
  if (chroma1p * chroma2p !== 0) {
    if (Math.abs(hue1p - hue2p) > 180) {
      averageHueP = hue1p + hue2p < 360 ? (hue1p + hue2p + 360) / 2 : (hue1p + hue2p - 360) / 2;
    } else {
      averageHueP = (hue1p + hue2p) / 2;
    }
  }

  const hueWeight =
    1 -
    0.17 * Math.cos((averageHueP - 30) * toRad) +
    0.24 * Math.cos(2 * averageHueP * toRad) +
    0.32 * Math.cos((3 * averageHueP + 6) * toRad) -
    0.2 * Math.cos((4 * averageHueP - 63) * toRad);
  const rotationTerm = 30 * Math.exp(-(((averageHueP - 275) / 25) ** 2));
  const rotation = 2 * Math.sqrt(averageChromaP ** 7 / (averageChromaP ** 7 + 25 ** 7));
  const scaleLightness = 1 + (0.015 * (averageLightness - 50) ** 2) / Math.sqrt(20 + (averageLightness - 50) ** 2);
  const scaleChroma = 1 + 0.045 * averageChromaP;
  const scaleHue = 1 + 0.015 * averageChromaP * hueWeight;
  const crossRotation = -rotation * Math.sin(2 * rotationTerm * toRad);

  return Math.sqrt(
    (deltaLightness / scaleLightness) ** 2 +
      (deltaChroma / scaleChroma) ** 2 +
      (deltaHue / scaleHue) ** 2 +
      crossRotation * (deltaChroma / scaleChroma) * (deltaHue / scaleHue),
  );
}

/**
 * 生成品牌色阶。
 *
 * @param color 品牌色（`#rrggbb`，大小写不限）
 * @param step 档数，默认 10（TDesign 的 --td-brand-color-1..10 就是 10 档）
 */
export function buildColorGradation(color: string, step = 10): ColorGradation {
  const input = String(color).toLowerCase();
  const hct = Hct.fromInt(argbFromHex(COLOR_ALIASES[input] || input));
  const band = bandOf(hct.hue);
  const tones = tonesOf(band, step);

  const whiteHct = Hct.fromInt(argbFromHex('#ffffff'));
  const isWhite = hct.hue === whiteHct.hue && hct.chroma === whiteHct.chroma && hct.tone === whiteHct.tone;
  const chromas = isWhite ? new Array(step).fill(0) : chromasOf(band, hct.chroma, step);

  const toHex = (hue: number, chroma: number, tone: number) => hexFromArgb(Hct.from(hue, chroma, tone).toInt());
  const entries = tones.map((tone, index) => ({
    hue: hct.hue,
    chroma: typeof chromas[index] === 'number' ? chromas[index] : hct.chroma,
    tone,
  }));

  const originLab = rgbToLab(hexToRgb(input));
  let primary = 0;
  let closest = Infinity;
  entries.forEach((entry, index) => {
    const difference = colorDifference(rgbToLab(hexToRgb(toHex(entry.hue, entry.chroma, entry.tone))), originLab);
    if (difference < closest) {
      closest = difference;
      primary = index;
    }
  });

  // 原始色的 tone 落在该带区间之外（纯白、纯黑这类极端色）时，primary 档直接写原始色，
  // 否则站点选的色会在色阶里「消失」。
  const keepOrigin = hct.tone > band.toneRange[1] || hct.tone < band.toneRange[0];
  const colors = entries.map((entry, index) => {
    if (keepOrigin && index === primary) return input;

    return toHex(entry.hue, entry.chroma, entry.tone);
  });

  return { colors, primary };
}