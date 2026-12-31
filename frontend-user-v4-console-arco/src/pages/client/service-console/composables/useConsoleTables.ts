import type { TableColumnData } from '@arco-design/web-vue';
import { ACCOUNT_TRANSACTION_EVENT_MAP, getStatusLabel } from '@shared/statusConfig';

import { t } from '@/locales';
import type { FinanceLedgerRecord } from '@/types/client';

export const securityColumns: TableColumnData[] = [
  { dataIndex: 'direction_label', title: t('serviceConsole.security.direction') },
  { dataIndex: 'protocol_label', title: t('serviceConsole.security.protocol') },
  { dataIndex: 'port', title: t('serviceConsole.security.port') },
  { dataIndex: 'ip', title: t('serviceConsole.security.source') },
  { dataIndex: 'description', title: t('serviceConsole.security.description') },
  { dataIndex: 'operation', slotName: 'operation', title: t('common.action'), width: 96 },
];

/** 快照 / 备份两段列表共用一套列（两段的记录结构一致，只是 type 不同） */
export const snapshotColumns: TableColumnData[] = [
  { dataIndex: 'name', title: t('serviceConsole.tables.snapshotName'), minWidth: 160 },
  { dataIndex: 'disk_name', title: t('serviceConsole.tables.snapshotDisk'), minWidth: 128 },
  { dataIndex: 'size_gb', slotName: 'size_gb', title: t('serviceConsole.tables.snapshotSize'), width: 100 },
  { dataIndex: 'created_at', title: t('serviceConsole.tables.snapshotCreatedAt'), minWidth: 160 },
  { dataIndex: 'status', title: t('serviceConsole.tables.snapshotStatus'), width: 110 },
  { dataIndex: 'operation', slotName: 'operation', title: t('common.action'), width: 140 },
];

export const natColumns: TableColumnData[] = [
  { dataIndex: 'name', title: t('serviceConsole.nat.nameLabel') },
  { dataIndex: 'external_address', title: t('serviceConsole.nat.publicAddress') },
  { dataIndex: 'internal_port', title: t('serviceConsole.nat.internalPortLabel') },
  { dataIndex: 'protocol_label', title: t('serviceConsole.security.protocol') },
  { dataIndex: 'operation', slotName: 'operation', title: t('common.action'), width: 96 },
];

export const logColumns: TableColumnData[] = [
  { dataIndex: 'created_at', title: t('serviceConsole.tables.logActionTime'), minWidth: 160 },
  { dataIndex: 'action_label', title: t('common.action') },
  { dataIndex: 'summary', title: t('serviceConsole.tables.logSummary'), minWidth: 288 },
  { dataIndex: 'actor_name', title: t('serviceConsole.tables.logOperator') },
  { dataIndex: 'ip_address', title: t('serviceConsole.tables.logIpAddress') },
];

export const financeColumns: TableColumnData[] = [
  { dataIndex: 'occurred_at', title: t('serviceConsole.tables.financeOccurredAt'), minWidth: 160 },
  {
    dataIndex: 'event_type',
    slotName: 'event_type',
    title: t('serviceConsole.tables.financeEventType'),
    minWidth: 128,
  },
  {
    dataIndex: 'amount',
    slotName: 'amount',
    title: t('serviceConsole.tables.financeAmount'),
    minWidth: 112,
    align: 'right',
  },
  { dataIndex: 'summary', slotName: 'summary', title: t('serviceConsole.tables.financeDescription'), minWidth: 256 },
  {
    dataIndex: 'invoice_no',
    slotName: 'invoice_no',
    title: t('serviceConsole.tables.financeInvoiceNo'),
    minWidth: 160,
  },
];

export function resolveFinanceTagColor(row: FinanceLedgerRecord) {
  const sceneKey = resolveFinanceBusinessKey(row);
  if (sceneKey.includes('refund') || String(row?.event_type || '').includes('refund')) return 'red';
  if (sceneKey === 'auto_renew') return 'green';
  if (sceneKey === 'manual_renew') return 'orange';
  if (sceneKey === 'purchase') return 'arcoblue';

  const badgeType = String(row?.display?.badge_type || '').trim();
  if (badgeType === 'success') return 'green';
  if (badgeType === 'danger') return 'red';
  const amount = Number(row?.change_amount || 0);
  if (amount > 0) return 'green';
  if (amount < 0) return 'red';
  return 'gray';
}

export function resolveFinanceBusinessLabel(row: FinanceLedgerRecord) {
  const sceneKey = resolveFinanceBusinessKey(row);
  if (sceneKey.includes('refund') || String(row?.event_type || '').includes('refund'))
    return t('serviceConsole.tables.eventRefunded');
  if (sceneKey === 'auto_renew') return t('serviceConsole.tables.eventAutoRenew');
  if (sceneKey === 'manual_renew') return t('serviceConsole.tables.eventManualRenew');
  if (sceneKey === 'purchase') return t('serviceConsole.tables.eventPurchase');

  const label = String(
    row?.business_scene_label ||
      row?.invoice?.business_scene_label ||
      row?.display?.business_scene_label ||
      row?.invoice?.type_label ||
      resolveFinanceEventLabel(row?.event_type) ||
      '--',
  );
  if (label.includes('退款')) return t('serviceConsole.tables.eventRefunded');
  if (label === '购买') return t('serviceConsole.tables.eventPurchase');

  return label;
}

export function resolveFinanceEventLabel(eventType: unknown) {
  const normalized = String(eventType || '').trim();
  return normalized ? getStatusLabel(ACCOUNT_TRANSACTION_EVENT_MAP, normalized) : '';
}

function resolveFinanceBusinessKey(row: FinanceLedgerRecord) {
  return String(row?.business_scene || row?.invoice?.business_scene || '').trim();
}
