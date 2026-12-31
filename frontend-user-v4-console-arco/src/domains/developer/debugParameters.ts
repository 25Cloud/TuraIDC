import type { Operation } from './explorer';
import { fieldKey } from './explorer';

export interface Entry {
  id: string;
  time: number;
  params: Record<string, string>;
  partial: boolean;
  status?: number;
  ms?: number;
}

function numericOptions(data: unknown) {
  return (
    !!data &&
    typeof data === 'object' &&
    !Array.isArray(data) &&
    Object.entries(data).every(
      ([key, n]) =>
        /^(?:os|os_id|bw|cpu|ram|memory|disk|bandwidth)$/.test(key) &&
        (typeof n === 'string' || typeof n === 'number') &&
        /^\d{1,12}$/.test(String(n)),
    )
  );
}

function allowed(key: string, value: string) {
  if (typeof value !== 'string' || value.length > 2048) return false;
  if (
    /^(?:path\.(?:product|service|invoice|payment|entry|webhook|batch|delivery)|body\.(?:product_id|service_id|os_id)|(?:query|body)\.quantity|query\.(?:page|page_size))$/.test(
      key,
    )
  ) {
    return /^\d{1,18}$/.test(value);
  }
  if (key === 'query.product_ids') return /^[1-9]\d{0,17}(?:,[1-9]\d{0,17}){0,99}$/.test(value);
  if (/^(?:query|body)\.billing_cycle$/.test(key)) {
    return /^(?:monthly|quarterly|semiannually|annually|yearly|biennially|triennially|onetime|hourly|daily)$/.test(
      value,
    );
  }
  if (/^query\.(?:created_from|created_to|expires_from|expires_to|start_date|end_date)$/.test(key))
    return /^\d{4}-\d\d-\d\d$/.test(value);
  if (!['query.config', 'body.config', 'query.config_by_product'].includes(key)) return false;
  try {
    const data = JSON.parse(value);
    if (key !== 'query.config_by_product') return numericOptions(data);
    return (
      !!data &&
      typeof data === 'object' &&
      !Array.isArray(data) &&
      Object.entries(data).every(([id, row]) => /^[1-9]\d{0,17}$/.test(id) && numericOptions(row))
    );
  } catch {
    return false;
  }
}

// 从当前文档参数逐项提取，不保存原始 URL、请求头、自由文本、确认值、幂等标识或响应体。
export function safeParameters(op: Operation, values: Record<string, string>) {
  const params: Record<string, string> = {};
  let partial = false;
  for (const field of op.parameters) {
    const key = fieldKey(field);
    const value = values[key];
    if (!value) continue;
    if (allowed(key, value)) {
      params[key] = key.includes('.config') ? JSON.stringify(JSON.parse(value)) : value;
    } else {
      partial = true;
    }
  }
  return { params, partial };
}

export function validEntry(value: unknown, operations: Operation[]): value is Entry {
  const row = value as Entry;
  const op = operations.find((item) => item.id === row?.id);
  if (
    !op ||
    !Number.isSafeInteger(row.time) ||
    typeof row.partial !== 'boolean' ||
    !row.params ||
    typeof row.params !== 'object' ||
    Array.isArray(row.params)
  ) {
    return false;
  }
  if (row.status != null && (op.method !== 'GET' || !Number.isInteger(row.status) || !Number.isInteger(row.ms)))
    return false;
  return Object.entries(row.params).every(
    ([key, v]) => op.parameters.some((f) => fieldKey(f) === key) && allowed(key, v),
  );
}
