/**
 * 开放接口监控（/v2/admin/open-api/monitor 与 /v2/client/api-keys/monitor）的共享类型与安全格式化工具。
 *
 * 口径以主分支后端 `App\Services\OpenApi\ApiMonitor` 为准：
 *   - 仅统计 channel=open_api 的调用日志，HTTP 400 及以上计为失败；
 *   - 1 天窗按小时分桶（今天 00:00 至今），7/30 天窗按自然日分桶（含今天）；
 *   - 调用量 / 失败数 / 429 / 5xx / 未归属 / 平均耗时来自聚合查询；
 *   - P95、热门路由与慢调用来自最近 SAMPLE_LIMIT（接口返回 sample_limit）条调用样本；
 *   - 状态、密钥、用户筛选由服务端执行，筛选后所有指标与明细同时生效；
 *   - 客户端账号范围只来自登录态，请求参数里绝不能出现 user_id。
 *
 * 后端字段缺失或类型异常时统一归一化为 null / 0 / []，组件按空态降级，不直接对 undefined 做运算。
 */

export const MONITOR_DAYS = [1, 7, 30] as const;
export type MonitorDays = (typeof MONITOR_DAYS)[number];

/** 传给监控接口的筛选条件；user_id 仅管理端有意义。 */
export interface MonitorFilters {
  days: MonitorDays | number;
  key_id?: number;
  status?: number;
  user_id?: number;
}

/** 归一化后的字段都可直接用于展示；未知/缺失字段为 null、0 或空数组。 */
export interface MonitorSummary {
  calls: number | null;
  success: number | null;
  failures: number;
  success_rate: number | null;
  avg_ms: number | null;
  p95: number | null;
  sample: number;
  limited: number;
  server_errors: number;
  unassigned: number;
  scope_calls: number | null;
  sample_from: string | null;
  sample_limit: number | null;
}

export interface MonitorBucket {
  label: string;
  bucket: string;
  calls: number;
  failures: number;
  limited: number;
  server_errors: number;
  unassigned: number;
  elapsed: number;
  avg_ms: number | null;
  success_rate: number | null;
}

export interface MonitorCode {
  status: number | null;
  business: number | null;
  calls: number;
}

export interface MonitorCall {
  id: number | null;
  key_id: number | null;
  user_id: number | null;
  time: string;
  method: string;
  path: string;
  status: number | null;
  business: number | null;
  request_id: string;
  ms: number | null;
}

export interface MonitorRank {
  id: number | null;
  calls: number;
  failures: number;
  name: string | null;
  key_prefix: string | null;
}

export interface MonitorRoute {
  route: string;
  calls: number;
  failures: number;
  elapsed: number;
  avg_ms: number | null;
}

export interface MonitorAlert {
  id: number | null;
  key_id: number | null;
  time: string;
  event: string;
}

export interface MonitorLimit {
  time: string;
  quiet: boolean;
}

/**
 * 接口返回归一化后的监控报表。
 * 可选字段 `failed_routes` / `alerts` / `limit` 只有后端提供时才有内容，
 * 组件不依赖它们存在；不包含报价、邮箱、手机号、IP、密钥哈希等敏感字段。
 */
export interface MonitorReport {
  summary: MonitorSummary;
  trend: MonitorBucket[];
  codes: MonitorCode[];
  recent: MonitorCall[];
  slow: MonitorCall[];
  keys: MonitorRank[];
  users: MonitorRank[];
  routes: MonitorRoute[];
  failed_routes: MonitorRoute[];
  alerts: MonitorAlert[];
  limit: MonitorLimit | null;
  days: number | null;
  bucket: string | null;
  from: string | null;
  as_of: string | null;
  timezone: string | null;
  sample_limit: number | null;
}

function asRecord(value: unknown): Record<string, unknown> {
  return value !== null && typeof value === 'object' && !Array.isArray(value) ? (value as Record<string, unknown>) : {};
}

function asArray(value: unknown): unknown[] {
  return Array.isArray(value) ? value : [];
}

/** 任意输入转有限数字；null/undefined/NaN/Infinity 与非数字字符串返回 null。 */
export function toFiniteNumber(value: unknown): number | null {
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : null;
  }
  if (typeof value === 'string' && value.trim() !== '') {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : null;
  }
  return null;
}

/** 计数类字段：非负整数，缺失或非法时回退 0。 */
export function toCount(value: unknown): number {
  const parsed = toFiniteNumber(value);
  return parsed === null ? 0 : Math.max(0, Math.trunc(parsed));
}

function toText(value: unknown): string {
  if (typeof value === 'string') return value;
  if (typeof value === 'number' && Number.isFinite(value)) return String(value);
  return '';
}

function toTextOrNull(value: unknown): string | null {
  const text = toText(value);
  return text === '' ? null : text;
}

/** 正整数 ID（>0）；非法或缺失返回 null。 */
function toId(value: unknown): number | null {
  const parsed = toFiniteNumber(value);
  if (parsed === null) return null;
  const id = Math.trunc(parsed);
  return id > 0 ? id : null;
}

/** 日志里的 api_key_id=0 是「未归属」哨兵，需原样保留 0；仅非法值回退 null。 */
function toIdOrZero(value: unknown): number | null {
  const parsed = toFiniteNumber(value);
  if (parsed === null) return null;
  const id = Math.trunc(parsed);
  return id >= 0 ? id : null;
}

function toPositiveCount(value: unknown): number | null {
  const parsed = toFiniteNumber(value);
  if (parsed === null || parsed <= 0) return null;
  return Math.trunc(parsed);
}

/** 时间窗只允许 1 / 7 / 30，其余值一律回退 1（与后端允许列表一致）。 */
export function normalizeMonitorDays(value: unknown): MonitorDays {
  const parsed = toFiniteNumber(value);
  return parsed === 7 || parsed === 30 ? parsed : 1;
}

/** 正整数 ID 解析；允许数字或纯数字字符串（不允许 0、小数、科学计数法）。 */
export function normalizeId(value: unknown): number | undefined {
  if (typeof value === 'number') {
    return Number.isSafeInteger(value) && value > 0 ? value : undefined;
  }
  if (typeof value === 'string') {
    const text = value.trim();
    if (!/^[1-9]\d*$/.test(text)) return undefined;
    const parsed = Number(text);
    return Number.isSafeInteger(parsed) ? parsed : undefined;
  }
  return undefined;
}

/** 状态筛选只接受 HTTP 400–599（客户端 `/api-keys/monitor` 也允许 400–599，不限于失败状态）。 */
export function normalizeMonitorStatus(value: unknown): number | undefined {
  const parsed = toFiniteNumber(value);
  if (parsed === null || !Number.isInteger(parsed) || parsed < 400 || parsed > 599) return undefined;
  return parsed;
}

/**
 * 组装查询参数。
 *
 * 客户端调用方不传 `{ admin: true }` 时，即使 filters 误带 user_id 也会被剥掉：
 * 主分支后端 `/api-keys/monitor` 对 user_id 的校验是 `missing`，带空值也会 422。
 */
export function buildMonitorParams(
  filters: MonitorFilters | null | undefined,
  options: { admin?: boolean } = {},
): Record<string, number> {
  const source = filters ?? { days: 1 };
  const params: Record<string, number> = { days: normalizeMonitorDays(source.days) };

  const keyId = normalizeId(source.key_id);
  if (keyId !== undefined) params.key_id = keyId;

  const status = normalizeMonitorStatus(source.status);
  if (status !== undefined) params.status = status;

  if (options.admin) {
    const userId = normalizeId(source.user_id);
    if (userId !== undefined) params.user_id = userId;
  }

  return params;
}

/** 判断接口 payload 是否像一份监控报表，避免把空对象/异常结构当作全 0 数据展示。 */
export function isMonitorReportPayload(raw: unknown): boolean {
  if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return false;
  const record = raw as Record<string, unknown>;
  return Object.keys(asRecord(record.summary)).length > 0 || Array.isArray(record.trend);
}

function normalizeSummary(raw: unknown): MonitorSummary {
  const record = asRecord(raw);
  return {
    calls: toFiniteNumber(record.calls),
    success: toFiniteNumber(record.success),
    failures: toCount(record.failures),
    success_rate: toFiniteNumber(record.success_rate),
    avg_ms: toFiniteNumber(record.avg_ms),
    p95: toFiniteNumber(record.p95),
    sample: toCount(record.sample),
    limited: toCount(record.limited),
    server_errors: toCount(record.server_errors),
    unassigned: toCount(record.unassigned),
    scope_calls: toFiniteNumber(record.scope_calls),
    sample_from: toTextOrNull(record.sample_from),
    sample_limit: toPositiveCount(record.sample_limit),
  };
}

function normalizeBucket(raw: unknown): MonitorBucket {
  const record = asRecord(raw);
  const calls = toCount(record.calls);
  const failures = toCount(record.failures);
  const elapsed = toCount(record.elapsed);
  const avgMs = toFiniteNumber(record.avg_ms);
  const successRate = toFiniteNumber(record.success_rate);
  return {
    label: toText(record.label) || toText(record.bucket),
    bucket: toText(record.bucket),
    calls,
    failures,
    limited: toCount(record.limited),
    server_errors: toCount(record.server_errors),
    unassigned: toCount(record.unassigned),
    elapsed,
    avg_ms: avgMs ?? (calls > 0 ? Math.round(elapsed / calls) : null),
    success_rate: successRate ?? (calls > 0 ? Math.round(((calls - failures) * 10000) / calls) / 100 : null),
  };
}

function normalizeCode(raw: unknown): MonitorCode {
  const record = asRecord(raw);
  return {
    status: toFiniteNumber(record.status),
    business: toFiniteNumber(record.business),
    calls: toCount(record.calls),
  };
}

function normalizeCall(raw: unknown): MonitorCall {
  const record = asRecord(raw);
  return {
    id: toId(record.id),
    key_id: toIdOrZero(record.key_id),
    user_id: toIdOrZero(record.user_id),
    time: toText(record.time),
    method: toText(record.method),
    path: toText(record.path),
    status: toFiniteNumber(record.status),
    business: toFiniteNumber(record.business),
    request_id: toText(record.request_id),
    ms: toFiniteNumber(record.ms),
  };
}

function normalizeRank(raw: unknown): MonitorRank {
  const record = asRecord(raw);
  return {
    id: toId(record.id),
    calls: toCount(record.calls),
    failures: toCount(record.failures),
    name: toTextOrNull(record.name),
    key_prefix: toTextOrNull(record.key_prefix),
  };
}

function normalizeRoute(raw: unknown): MonitorRoute {
  const record = asRecord(raw);
  const calls = toCount(record.calls);
  const elapsed = toCount(record.elapsed);
  return {
    route: toText(record.route),
    calls,
    failures: toCount(record.failures),
    elapsed,
    avg_ms: toFiniteNumber(record.avg_ms) ?? (calls > 0 ? Math.round(elapsed / calls) : null),
  };
}

function normalizeAlert(raw: unknown): MonitorAlert {
  const record = asRecord(raw);
  return {
    id: toId(record.id),
    key_id: toIdOrZero(record.key_id),
    time: toText(record.time),
    event: toText(record.event),
  };
}

function normalizeLimit(raw: unknown): MonitorLimit | null {
  if (raw === null || typeof raw !== 'object' || Array.isArray(raw)) return null;
  const record = raw as Record<string, unknown>;
  const time = toText(record.time);
  if (!time) return null;
  return { time, quiet: record.quiet === true };
}

/** 把接口原始数据归一化为组件可直接消费的 MonitorReport；永不抛错。 */
export function normalizeMonitorReport(raw: unknown): MonitorReport {
  const record = asRecord(raw);
  return {
    summary: normalizeSummary(record.summary),
    trend: asArray(record.trend).map(normalizeBucket),
    codes: asArray(record.codes).map(normalizeCode),
    recent: asArray(record.recent).map(normalizeCall),
    slow: asArray(record.slow).map(normalizeCall),
    keys: asArray(record.keys).map(normalizeRank),
    users: asArray(record.users).map(normalizeRank),
    routes: asArray(record.routes).map(normalizeRoute),
    failed_routes: asArray(record.failed_routes).map(normalizeRoute),
    alerts: asArray(record.alerts).map(normalizeAlert),
    limit: normalizeLimit(record.limit),
    days: toFiniteNumber(record.days),
    bucket: toTextOrNull(record.bucket),
    from: toTextOrNull(record.from),
    as_of: toTextOrNull(record.as_of),
    timezone: toTextOrNull(record.timezone),
    sample_limit: toPositiveCount(record.sample_limit),
  };
}

const numberFormatter = new Intl.NumberFormat('en-US', { maximumFractionDigits: 2 });

/** 数字格式化：null / undefined / NaN 一律显示为 —，不抛错。 */
export function formatMonitorNumber(value: unknown): string {
  const parsed = toFiniteNumber(value);
  return parsed === null ? '—' : numberFormatter.format(parsed);
}

export function formatMonitorDuration(value: unknown): string {
  const parsed = toFiniteNumber(value);
  return parsed === null ? '—' : `${numberFormatter.format(parsed)} ms`;
}

export function formatMonitorPercent(value: unknown): string {
  const parsed = toFiniteNumber(value);
  return parsed === null ? '—' : `${numberFormatter.format(parsed)}%`;
}
