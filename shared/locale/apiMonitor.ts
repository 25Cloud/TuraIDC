/**
 * 开放接口监控文案（管理端、用户控制台共用）。
 *
 * 不并入各端的大语言包：监控组件是 shared 组件，两端 locale JSON 结构不同，
 * 文案在这里按四语言独立维护，由调用方把当前 locale（zh_CN / zh_TW / zh_HK / en_US）传入。
 * 口径严格对应主分支 `App\Services\OpenApi\ApiMonitor`：
 *   - 状态筛选作用于全部指标与明细；
 *   - 调用量等聚合指标为精确值，P95 / 热门路由 / 慢调用来自有界样本；
 *   - 后端未缓存监控结果，文案不得宣称「缓存 30 秒」或「全量分位值」。
 */

const zhCN = {
  title: 'API 监控',
  today: '今天',
  days: '近 {n} 天',
  period: '时间窗',
  key: '密钥 ID',
  user: '用户 ID',
  allKeys: '全部密钥',
  allStatus: '全部状态',
  refresh: '刷新',
  filter: '查询',
  reset: '重置',
  retry: '重试',
  loading: '正在读取监控数据…',
  invalid: '请输入有效的正整数 ID（状态筛选需为 400–599）',
  empty: '所选范围内没有调用记录',
  emptyFiltered: '所选筛选条件下没有调用记录',
  failed: '暂时无法读取统计，请重试。',
  forbidden: '当前管理员账号没有查看开放接口监控的权限（open_api.view），请联系超级管理员授权。',
  calls: '调用量',
  rate: 'HTTP 成功率',
  failures: '失败次数',
  limited: '429 限流',
  errors: '5xx 服务端错误',
  unassigned: '未归属密钥',
  avg: '平均耗时',
  p95: 'P95 耗时',
  success: '成功',
  trend: '调用趋势',
  timing:
    '统计口径：HTTP 400 及以上计为失败；1 天为今天 00:00 至今，7/30 天为含今天在内的最近 7/30 个自然日；状态筛选作用于调用指标与明细，告警事件不受状态筛选影响。',
  sampleWithFrom:
    'P95、热门路由与慢调用基于最近 {limit} 条调用样本（当前样本 {n} 条，最早至 {from}）；调用量、失败数、429、5xx、未归属与平均耗时由当前筛选范围的聚合查询精确计算。',
  sampleNoFrom:
    'P95、热门路由与慢调用基于最近 {limit} 条调用样本（当前样本 {n} 条）；调用量、失败数、429、5xx、未归属与平均耗时由当前筛选范围的聚合查询精确计算。',
  sampleNoLimit:
    'P95、热门路由与慢调用基于最近一批调用样本（当前样本 {n} 条）；调用量、失败数、429、5xx、未归属与平均耗时由当前筛选范围的聚合查询精确计算。',
  analysis: '异常分析',
  code: '业务码',
  action: '排查建议',
  none: '没有失败记录',
  noData: '暂无数据',
  hint400: '核对请求格式和必填参数',
  hint401: '核对密钥状态和认证方式',
  hint403: '核对权限、IP 白名单和资源归属',
  hint404: '核对接口路径和资源编号',
  hint409: '检查资源状态和幂等标识',
  hint422: '核对参数取值、商品配置和计费周期',
  hint429: '降低并发，按限流提示延后重试',
  hint500: '保留请求编号，联系技术支持',
  hintOther: '按请求编号排查调用日志',
  hot: '热门路由',
  endpoint: '接口',
  keys: '密钥排行',
  users: '用户排行',
  recent: '最近失败',
  slowCalls: '慢调用',
  duration: '耗时',
  time: '时间',
  request: '请求编号',
  details: '查看调用日志',
  httpStatus: 'HTTP',
  events: '告警与恢复',
  limiting: '平台近期触发限流，最后一次发生于',
  quiet: '平台限流已平息，最后一次发生于',
  event_quotes: '连续报价失败',
  event_quotes_recovered: '报价已恢复',
  event_balance: '余额不足',
  event_balance_recovered: '支付已恢复',
  event_server: '连续服务端错误',
  event_server_recovered: '服务端调用已恢复',
  event_rate: '请求受限',
  event_rate_recovered: '请求已恢复',
} as const;

export type ApiMonitorMessageKey = keyof typeof zhCN;
type MonitorMessages = Record<ApiMonitorMessageKey, string>;

const enUS: MonitorMessages = {
  title: 'API monitoring',
  today: 'Today',
  days: 'Last {n} days',
  period: 'Time range',
  key: 'Key ID',
  user: 'User ID',
  allKeys: 'All keys',
  allStatus: 'All statuses',
  refresh: 'Refresh',
  filter: 'Apply',
  reset: 'Reset',
  retry: 'Retry',
  loading: 'Loading monitoring data…',
  invalid: 'Enter a valid positive integer ID (status must be between 400 and 599).',
  empty: 'No calls in this range',
  emptyFiltered: 'No calls match the selected filters',
  failed: 'Unable to load metrics. Try again.',
  forbidden: 'This admin account cannot view Open API monitoring (open_api.view). Ask a super admin for access.',
  calls: 'Calls',
  rate: 'HTTP success rate',
  failures: 'Failures',
  limited: '429 rate limited',
  errors: '5xx server errors',
  unassigned: 'Unassigned calls',
  avg: 'Mean latency',
  p95: 'P95 latency',
  success: 'Successful',
  trend: 'Call volume',
  timing:
    'Method: HTTP 400 and above count as failures. A 1-day window covers today from 00:00 until now; 7/30-day windows cover the last 7/30 calendar days including today. The status filter applies to call metrics and tables; alert events are not affected by it.',
  sampleWithFrom:
    'P95, top routes and slowest calls use the latest {limit} calls as a bounded sample ({n} calls in this sample, as early as {from}). Calls, failures, 429, 5xx, unassigned calls and mean latency are computed by aggregation over the current filter scope.',
  sampleNoFrom:
    'P95, top routes and slowest calls use the latest {limit} calls as a bounded sample ({n} calls in this sample). Calls, failures, 429, 5xx, unassigned calls and mean latency are computed by aggregation over the current filter scope.',
  sampleNoLimit:
    'P95, top routes and slowest calls use a bounded sample of recent calls ({n} calls in this sample). Calls, failures, 429, 5xx, unassigned calls and mean latency are computed by aggregation over the current filter scope.',
  analysis: 'Error breakdown',
  code: 'Business code',
  action: 'Suggested action',
  none: 'No failures',
  noData: 'No data',
  hint400: 'Check request format and required fields',
  hint401: 'Check key status and authentication',
  hint403: 'Check permissions, IP allowlist and ownership',
  hint404: 'Check path and resource ID',
  hint409: 'Check resource state and idempotency key',
  hint422: 'Check parameter values, product configuration and billing cycle',
  hint429: 'Reduce concurrency and respect retry delays',
  hint500: 'Save the request ID and contact support',
  hintOther: 'Look up the request ID in the logs',
  hot: 'Top routes',
  endpoint: 'Endpoint',
  keys: 'Top keys',
  users: 'Top users',
  recent: 'Recent failures',
  slowCalls: 'Slowest calls',
  duration: 'Latency',
  time: 'Time',
  request: 'Request ID',
  details: 'View logs',
  httpStatus: 'HTTP',
  events: 'Alerts and recoveries',
  limiting: 'Platform rate limiting was last triggered at',
  quiet: 'Platform rate limiting has subsided. Last triggered at',
  event_quotes: 'Repeated quote failures',
  event_quotes_recovered: 'Quotes recovered',
  event_balance: 'Insufficient balance',
  event_balance_recovered: 'Payments recovered',
  event_server: 'Repeated server errors',
  event_server_recovered: 'Server requests recovered',
  event_rate: 'Rate limited',
  event_rate_recovered: 'Requests recovered',
};

const zhTW: MonitorMessages = {
  title: 'API 監控',
  today: '今天',
  days: '近 {n} 天',
  period: '時間窗',
  key: '金鑰 ID',
  user: '使用者 ID',
  allKeys: '全部金鑰',
  allStatus: '全部狀態',
  refresh: '重新整理',
  filter: '查詢',
  reset: '重設',
  retry: '重試',
  loading: '正在讀取監控資料…',
  invalid: '請輸入有效的正整數 ID（狀態篩選需為 400–599）',
  empty: '所選範圍內沒有呼叫記錄',
  emptyFiltered: '所選篩選條件下沒有呼叫記錄',
  failed: '暫時無法讀取統計，請重試。',
  forbidden: '目前管理員帳號沒有查看開放介面監控的權限（open_api.view），請聯絡超級管理員授權。',
  calls: '呼叫量',
  rate: 'HTTP 成功率',
  failures: '失敗次數',
  limited: '429 限流',
  errors: '5xx 伺服器錯誤',
  unassigned: '未歸屬金鑰',
  avg: '平均耗時',
  p95: 'P95 耗時',
  success: '成功',
  trend: '呼叫趨勢',
  timing:
    '統計口徑：HTTP 400 及以上計為失敗；1 天為今天 00:00 至今，7/30 天為含今天在內的最近 7/30 個自然日；狀態篩選作用於呼叫指標與明細，告警事件不受狀態篩選影響。',
  sampleWithFrom:
    'P95、熱門路由與慢呼叫基於最近 {limit} 筆呼叫樣本（目前樣本 {n} 筆，最早至 {from}）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  sampleNoFrom:
    'P95、熱門路由與慢呼叫基於最近 {limit} 筆呼叫樣本（目前樣本 {n} 筆）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  sampleNoLimit:
    'P95、熱門路由與慢呼叫基於最近一批呼叫樣本（目前樣本 {n} 筆）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  analysis: '異常分析',
  code: '業務碼',
  action: '排查建議',
  none: '沒有失敗記錄',
  noData: '暫無資料',
  hint400: '核對請求格式和必填參數',
  hint401: '核對金鑰狀態和認證方式',
  hint403: '核對權限、IP 白名單和資源歸屬',
  hint404: '核對介面路徑和資源編號',
  hint409: '檢查資源狀態和冪等識別碼',
  hint422: '核對參數值、商品設定和計費週期',
  hint429: '降低並行數，按限流提示延後重試',
  hint500: '保留請求編號，聯絡技術支援',
  hintOther: '按請求編號排查呼叫記錄',
  hot: '熱門路由',
  endpoint: '介面',
  keys: '金鑰排行',
  users: '使用者排行',
  recent: '最近失敗',
  slowCalls: '慢呼叫',
  duration: '耗時',
  time: '時間',
  request: '請求編號',
  details: '查看呼叫記錄',
  httpStatus: 'HTTP',
  events: '告警與恢復',
  limiting: '平台近期觸發限流，最後一次發生於',
  quiet: '平台限流已平息，最後一次發生於',
  event_quotes: '連續報價失敗',
  event_quotes_recovered: '報價已恢復',
  event_balance: '餘額不足',
  event_balance_recovered: '付款已恢復',
  event_server: '連續伺服器錯誤',
  event_server_recovered: '伺服器呼叫已恢復',
  event_rate: '請求受限',
  event_rate_recovered: '請求已恢復',
};

const zhHK: MonitorMessages = {
  title: 'API 監控',
  today: '今天',
  days: '近 {n} 天',
  period: '時間窗',
  key: '金鑰 ID',
  user: '用戶 ID',
  allKeys: '全部金鑰',
  allStatus: '全部狀態',
  refresh: '重新整理',
  filter: '查詢',
  reset: '重設',
  retry: '重試',
  loading: '正在讀取監控資料…',
  invalid: '請輸入有效的正整數 ID（狀態篩選需為 400–599）',
  empty: '所選範圍內沒有呼叫記錄',
  emptyFiltered: '所選篩選條件下沒有呼叫記錄',
  failed: '暫時無法讀取統計，請重試。',
  forbidden: '目前管理員帳號沒有查看開放介面監控的權限（open_api.view），請聯絡超級管理員授權。',
  calls: '呼叫量',
  rate: 'HTTP 成功率',
  failures: '失敗次數',
  limited: '429 限流',
  errors: '5xx 伺服器錯誤',
  unassigned: '未歸屬金鑰',
  avg: '平均耗時',
  p95: 'P95 耗時',
  success: '成功',
  trend: '呼叫趨勢',
  timing:
    '統計口徑：HTTP 400 及以上計為失敗；1 天為今天 00:00 至今，7/30 天為含今天在內的最近 7/30 個自然日；狀態篩選作用於呼叫指標與明細，告警事件不受狀態篩選影響。',
  sampleWithFrom:
    'P95、熱門路由與慢呼叫基於最近 {limit} 筆呼叫樣本（目前樣本 {n} 筆，最早至 {from}）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  sampleNoFrom:
    'P95、熱門路由與慢呼叫基於最近 {limit} 筆呼叫樣本（目前樣本 {n} 筆）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  sampleNoLimit:
    'P95、熱門路由與慢呼叫基於最近一批呼叫樣本（目前樣本 {n} 筆）；呼叫量、失敗數、429、5xx、未歸屬與平均耗時由目前篩選範圍的聚合查詢精確計算。',
  analysis: '異常分析',
  code: '業務碼',
  action: '排查建議',
  none: '沒有失敗記錄',
  noData: '暫無資料',
  hint400: '核對請求格式和必填參數',
  hint401: '核對金鑰狀態和認證方式',
  hint403: '核對權限、IP 白名單和資源歸屬',
  hint404: '核對介面路徑和資源編號',
  hint409: '檢查資源狀態和冪等識別碼',
  hint422: '核對參數值、商品設定和計費週期',
  hint429: '降低並行數，按限流提示延後重試',
  hint500: '保留請求編號，聯絡技術支援',
  hintOther: '按請求編號排查呼叫記錄',
  hot: '熱門路由',
  endpoint: '介面',
  keys: '金鑰排行',
  users: '用戶排行',
  recent: '最近失敗',
  slowCalls: '慢呼叫',
  duration: '耗時',
  time: '時間',
  request: '請求編號',
  details: '查看呼叫記錄',
  httpStatus: 'HTTP',
  events: '告警與恢復',
  limiting: '平台近期觸發限流，最後一次發生於',
  quiet: '平台限流已平息，最後一次發生於',
  event_quotes: '連續報價失敗',
  event_quotes_recovered: '報價已恢復',
  event_balance: '餘額不足',
  event_balance_recovered: '付款已恢復',
  event_server: '連續伺服器錯誤',
  event_server_recovered: '伺服器呼叫已恢復',
  event_rate: '請求受限',
  event_rate_recovered: '請求已恢復',
};

export type MonitorLocale = 'zh_CN' | 'zh_TW' | 'zh_HK' | 'en_US';

export const apiMonitorMessages: Record<MonitorLocale, MonitorMessages> = {
  zh_CN: zhCN,
  zh_TW: zhTW,
  zh_HK: zhHK,
  en_US: enUS,
};

/** 把任意语言标签归一到四语言之一；识别不了回退简体中文。 */
export function resolveMonitorLocale(locale: unknown): MonitorLocale {
  const tag = typeof locale === 'string' ? locale.trim().toLowerCase().replace(/-/g, '_') : '';
  if (tag === 'en_us' || tag === 'en' || tag.startsWith('en_')) return 'en_US';
  if (tag === 'zh_tw' || tag === 'zh_hant_tw') return 'zh_TW';
  if (tag === 'zh_hk' || tag === 'zh_hant_hk' || tag === 'zh_hant' || tag.startsWith('zh_h')) return 'zh_HK';
  return 'zh_CN';
}

function interpolate(template: string, values?: Record<string, string | number>): string {
  if (!values) return template;
  return template.replace(/\{(\w+)\}/g, (match, name: string) => {
    const value = values[name];
    return value === undefined || value === null ? match : String(value);
  });
}

/** 按 key 取监控文案，支持 `{n}` 这类占位符；缺 key 时回退简体中文。 */
export function monitorText(
  locale: unknown,
  key: ApiMonitorMessageKey,
  values?: Record<string, string | number>,
): string {
  const table = apiMonitorMessages[resolveMonitorLocale(locale)];
  const template = table[key] ?? zhCN[key] ?? key;
  return interpolate(template, values);
}

/**
 * 动态 key 文案（错误码排查建议 `hint400`、告警事件 `event_xxx`）。
 * 查不到时原样返回 key，由调用方决定是否再回退原始值。
 */
export function monitorDynamicText(locale: unknown, key: string, values?: Record<string, string | number>): string {
  const table = apiMonitorMessages[resolveMonitorLocale(locale)] as Record<string, string>;
  const fallback = zhCN as unknown as Record<string, string>;
  const template = table[key] ?? fallback[key];
  return template === undefined ? key : interpolate(template, values);
}
