import type { Component } from 'vue';

import { t } from '@/locales';

import AreaTab from './tabs/AreaTab.vue';
import FinanceTab from './tabs/FinanceTab.vue';
import IsoTab from './tabs/IsoTab.vue';
import LogsTab from './tabs/LogsTab.vue';
import MonitorTab from './tabs/MonitorTab.vue';
import NatTab from './tabs/NatTab.vue';
import OverviewTab from './tabs/OverviewTab.vue';
import SecurityTab from './tabs/SecurityTab.vue';
import SnapshotTab from './tabs/SnapshotTab.vue';
import VncTab from './tabs/VncTab.vue';

export interface ServiceConsoleNavItem {
  key: string;
  label: string;
}

const consoleTabMeta: Record<string, string> = {
  overview: 'serviceConsole.overview',
  monitor: 'serviceConsole.monitorInfo',
  security: 'serviceConsole.security.title',
  // 快照/备份与 ISO 挂载是否出现由后端 capabilities 的 snapshot_supported / iso_supported 决定，
  // 这里只是把元数据登记好（顺序见 useConsoleCore 的 BUILTIN_TABS_ORDER）。
  snapshot: 'serviceConsole.snapshot.tab',
  iso: 'serviceConsole.iso.tab',
  nat: 'serviceConsole.nat.title',
  logs: 'serviceConsole.logs.title',
  finance: 'serviceConsole.financeLog',
  vnc: 'serviceConsole.vnc.title',
};

export const consoleTabComponents: Record<string, Component> = {
  overview: OverviewTab,
  monitor: MonitorTab,
  security: SecurityTab,
  snapshot: SnapshotTab,
  iso: IsoTab,
  nat: NatTab,
  logs: LogsTab,
  finance: FinanceTab,
  vnc: VncTab,
};

const builtinTabKeys = new Set(Object.keys(consoleTabComponents));

export function resolveConsoleNavItems(
  tabKeys: string[],
  areaLabels: Record<string, string> = {},
): ServiceConsoleNavItem[] {
  return tabKeys.map((key) => ({
    key,
    label: areaLabels[key] || (consoleTabMeta[key] ? t(consoleTabMeta[key]) : key),
  }));
}

/** 未注册的内置 key 视为上游自定义区域，走 iframe 隔离渲染 */
export function resolveConsoleTabComponent(tabKey: string): Component {
  return builtinTabKeys.has(tabKey) ? consoleTabComponents[tabKey] : AreaTab;
}
