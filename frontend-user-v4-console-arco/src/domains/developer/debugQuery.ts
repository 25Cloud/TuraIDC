import clientApi from '@/api/client';
import { t } from '@/locales';
import { apiBaseUrl } from '@/utils/request';

// 仅允许当前发布版本中的查询。每次领取新票据，禁止携带登录 Cookie、自动重试或跟随跳转。
export async function debugQuery(keyId: number, release: number, path: string, signal: AbortSignal, locale: string) {
  if (!path.startsWith('/api/v2/open/')) throw new Error(t('developer.failed'));
  const { data } = await clientApi.debugTicket(keyId, path.split('?')[0], release);
  if (signal.aborted || !data.ticket) throw new Error(t('developer.failed'));
  const start = performance.now();
  const response = await fetch(apiBaseUrl.replace(/\/api\/?$/, '') + path, {
    method: 'GET',
    signal,
    credentials: 'omit',
    cache: 'no-store',
    redirect: 'error',
    headers: { Authorization: `Bearer ${data.ticket}`, Accept: 'application/json', 'X-Locale': locale },
  });
  const raw = await response.text();
  const ms = Math.round(performance.now() - start);
  let body;
  try {
    body = JSON.parse(raw);
  } catch {
    /* 网关也可能返回纯文本 */
  }
  return {
    body,
    text: body == null ? raw : JSON.stringify(body, null, 2),
    status: response.status,
    ms,
    requestId: response.headers.get('X-Request-Id'),
  };
}

export function advice(
  status: number,
  body?: { code?: number; data?: { list?: { requires_config?: boolean; available?: boolean }[] } },
) {
  if (status >= 500) return t('tools.server');
  if (status >= 400) {
    const hints: Record<number, string> = {
      400: 'parameters',
      401: 'auth',
      403: 'denied',
      404: 'missing',
      409: 'conflict',
      422: 'parameters',
      429: 'slow',
    };
    return t(`tools.${hints[status] || 'failed'}`);
  }
  if (body?.code) return t('tools.failed');
  const list = body?.data?.list;
  if (Array.isArray(list)) {
    if (list.some((row) => row?.requires_config)) return t('tools.needsConfig');
    if (list.some((row) => row?.available === false)) return t('tools.notAvailable');
  }
  return '';
}
