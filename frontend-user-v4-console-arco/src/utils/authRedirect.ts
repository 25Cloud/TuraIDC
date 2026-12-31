// 路由已解码查询参数。站内路径中的编码保留原样，避免把下一页的查询值拆成多个参数。
export function resolveRedirectPath(raw: unknown, fallback = '/client/dashboard') {
  if (typeof raw !== 'string') return fallback;
  let path = raw;
  if (!path.startsWith('/')) {
    try {
      path = decodeURIComponent(path);
    } catch {
      return fallback;
    }
  }

  if (!path.startsWith('/') || /^\/[\\/]/.test(path) || /[\t\r\n]/.test(path)) return fallback;
  return path;
}

export function authRedirectQuery(raw: unknown) {
  const redirect = resolveRedirectPath(raw, '');
  return redirect ? { redirect } : {};
}
