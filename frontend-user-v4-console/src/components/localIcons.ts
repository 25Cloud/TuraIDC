import {
  BuildingIcon,
  CloudIcon,
  ComponentGridIcon,
  ControlPlatformIcon,
  DataBaseIcon,
  DesktopIcon,
  HardDiskStorageIcon,
  InternetIcon,
  LinkIcon,
  LockOnIcon,
  ServerIcon,
  ShopIcon,
  ToolsIcon,
} from 'tdesign-icons-vue-next';
import type { Component } from 'vue';

/**
 * 产品分组内置图标的本地组件表。
 *
 * key 与后端 ProductGroupIcon 归一后的 13 个规范 kebab 名一一对应，
 * 值是从 tdesign-icons-vue-next 显式引入的 SVG 图标组件：
 * `<ServerIcon />` 与 `<t-icon name="server" />` 渲染出的 DOM 完全一致
 * （同样是 `svg.t-icon.t-icon-server`），但前者不需要 `<t-icon name>`。
 * 后者的 Icon 组件会在挂载时通过 loadDefaultIcons 往页面里插入
 * `https://tdesign.gtimg.com/icon/0.4.5/fonts/index.js`（约 200KB 的第三方 sprite 脚本），
 * 首屏白白多下载一次并阻塞图标显示，因此这里全部改成显式组件。
 */
export const productGroupIcons: Record<string, Component> = {
  server: ServerIcon,
  cloud: CloudIcon,
  'control-platform': ControlPlatformIcon,
  building: BuildingIcon,
  desktop: DesktopIcon,
  internet: InternetIcon,
  'hard-disk-storage': HardDiskStorageIcon,
  'data-base': DataBaseIcon,
  link: LinkIcon,
  'lock-on': LockOnIcon,
  'component-grid': ComponentGridIcon,
  tools: ToolsIcon,
  shop: ShopIcon,
};

/** 按规范名取本地图标组件；未登记的名字返回 undefined，绝不回落到线上图标库。 */
export function resolveProductGroupIcon(name?: unknown): Component | undefined {
  const key = String(name ?? '').trim();

  return key ? productGroupIcons[key] : undefined;
}
