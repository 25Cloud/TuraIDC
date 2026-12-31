import {
  IconApps,
  IconCloud,
  IconCommon,
  IconDesktop,
  IconDriveFile,
  IconLink,
  IconLock,
  IconPublic,
  IconStorage,
  IconTags,
  IconTool,
} from '@arco-design/web-vue/es/icon';
import type { Component } from 'vue';

/**
 * 产品分组内置图标的本地组件表。
 *
 * key 与后端 ProductGroupIcon 归一后的 13 个规范 kebab 名一一对应，
 * 值是从 @arco-design/web-vue 显式引入的图标组件。
 * 全部本地引入，不按名称远程加载图标 sprite，避免首屏额外第三方请求。
 */
export const productGroupIcons: Record<string, Component> = {
  server: IconStorage,
  cloud: IconCloud,
  'control-platform': IconDesktop,
  building: IconCommon,
  desktop: IconDesktop,
  internet: IconPublic,
  'hard-disk-storage': IconDriveFile,
  'data-base': IconStorage,
  link: IconLink,
  'lock-on': IconLock,
  'component-grid': IconApps,
  tools: IconTool,
  shop: IconTags,
};

/** 按规范名取本地图标组件；未登记的名字返回 undefined，绝不回落到线上图标库。 */
export function resolveProductGroupIcon(name?: unknown): Component | undefined {
  const key = String(name ?? '').trim();

  return key ? productGroupIcons[key] : undefined;
}
