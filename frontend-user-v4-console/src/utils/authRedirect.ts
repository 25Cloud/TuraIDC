// 登录、注册、找回密码与路由守卫共用的回跳校验。
// 返回值始终是站内绝对路径；只解码到能判断路径安全为止，原始查询参数的编码保持不动，
// 避免把支付回跳里的嵌套查询（如 next=%2F...%26...）重复解码后拆坏。
const MAX_DECODE_DEPTH = 8;

function hasControlChar(value: string): boolean {
  for (let index = 0; index < value.length; index += 1) {
    const code = value.charCodeAt(index);
    if (code <= 0x1f || (code >= 0x7f && code <= 0x9f) || code === 0x2028 || code === 0x2029) {
      return true;
    }
  }
  return false;
}

// 整串只用于检查编码后的控制字符（路径/查询/hash 都拒绝）；不拿解码结果去跳转，
// 因此查询里的 https%3A%2F%2F、%26 等合法参数不会被拆开或误判成路径。
function hasEncodedControlChars(value: string): boolean {
  let probe = value;
  for (let depth = 0; depth < MAX_DECODE_DEPTH; depth += 1) {
    if (hasControlChar(probe)) {
      return true;
    }
    if (!probe.includes('%')) {
      return false;
    }

    let decoded: string;
    try {
      decoded = decodeURIComponent(probe);
    } catch {
      return false;
    }
    if (decoded === probe) {
      return false;
    }
    probe = decoded;
  }

  return hasControlChar(probe);
}

function isUnsafePath(path: string): boolean {
  return (
    !path.startsWith('/') ||
    // 拒绝协议相对地址及其编码/反斜杠变体；浏览器会把 \ 当成 / 处理。
    path.includes('//') ||
    path.includes('\\') ||
    hasControlChar(path)
  );
}

function isValidRedirectPath(path: string): boolean {
  if (isUnsafePath(path)) {
    return false;
  }

  // 逐层解码只用于校验：防止 %2F%2F、%5C、%09 或多重编码绕过；
  // 合法路径里的 %25 解码后变成字面量 %，再次解码失败时停止而不是误判。
  let probe = path;
  for (let depth = 0; depth < MAX_DECODE_DEPTH; depth += 1) {
    if (!probe.includes('%')) {
      return true;
    }

    let decoded: string;
    try {
      decoded = decodeURIComponent(probe);
    } catch {
      return depth > 0;
    }

    if (decoded === probe) {
      return true;
    }
    if (isUnsafePath(decoded)) {
      return false;
    }
    probe = decoded;
  }

  return false;
}

/**
 * 把 route.query.redirect 之类的原始值收敛成可安全跳转的站内绝对路径。
 *
 * 兼容两种入口：路由守卫/直接拼 URL 传入的已解码路径，以及退出登录用
 * encodeURIComponent 预编码过的路径；后者只解一层。
 */
export function resolveRedirectPath(raw: unknown, fallback = '/client/dashboard'): string {
  if (typeof raw !== 'string' || raw === '' || hasEncodedControlChars(raw)) {
    return fallback;
  }

  let target = raw;
  if (!target.startsWith('/')) {
    try {
      target = decodeURIComponent(target);
    } catch {
      return fallback;
    }
    if (hasEncodedControlChars(target)) {
      return fallback;
    }
  }

  const boundary = target.search(/[?#]/);
  const path = boundary === -1 ? target : target.slice(0, boundary);
  if (!isValidRedirectPath(path)) {
    return fallback;
  }

  return target;
}

export function authRedirectQuery(raw: unknown): Record<string, string> {
  const redirect = resolveRedirectPath(raw, '');
  return redirect ? { redirect } : {};
}
