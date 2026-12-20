/**
 * 浏览器侧 WebAuthn 工具。
 *
 * 后端（lbuchs/WebAuthn）以 useBase64UrlEncoding=true 输出，所以下发的
 * challenge / user.id / excludeCredentials[].id 都是 base64url 字符串，
 * 交给 navigator.credentials 之前必须还原成 ArrayBuffer；认证器返回的
 * 也是 ArrayBuffer，回传前再编码回 base64url。
 *
 * 只做格式转换与能力探测，不碰任何鉴权逻辑。
 */

export function isWebAuthnSupported(): boolean {
  return typeof window !== 'undefined' && typeof window.PublicKeyCredential !== 'undefined';
}

/** 浏览器是否具备平台认证器（触控 ID / Windows Hello）；不支持时仍可用安全密钥 */
export async function hasPlatformAuthenticator(): Promise<boolean> {
  if (
    !isWebAuthnSupported() ||
    typeof window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable !== 'function'
  ) {
    return false;
  }

  try {
    return await window.PublicKeyCredential.isUserVerifyingPlatformAuthenticatorAvailable();
  } catch {
    return false;
  }
}

export function base64UrlToBuffer(value: string): ArrayBuffer {
  const normalized = value.replace(/-/g, '+').replace(/_/g, '/');
  const padded = normalized + '='.repeat((4 - (normalized.length % 4)) % 4);
  const binary = atob(padded);
  const bytes = new Uint8Array(binary.length);

  for (let index = 0; index < binary.length; index += 1) {
    bytes[index] = binary.charCodeAt(index);
  }

  return bytes.buffer;
}

export function bufferToBase64Url(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer);
  let binary = '';

  for (let index = 0; index < bytes.length; index += 1) {
    binary += String.fromCharCode(bytes[index]);
  }

  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
}

interface ServerCreationOptions {
  challenge: string;
  rp?: { id?: string; name?: string };
  user?: { id: string; name?: string; displayName?: string };
  pubKeyCredParams?: PublicKeyCredentialParameters[];
  timeout?: number;
  excludeCredentials?: Array<{ id: string; type?: PublicKeyCredentialType; transports?: AuthenticatorTransport[] }>;
  authenticatorSelection?: AuthenticatorSelectionCriteria;
  attestation?: AttestationConveyancePreference;
  extensions?: AuthenticationExtensionsClientInputs;
}

interface ServerRequestOptions {
  challenge: string;
  timeout?: number;
  rpId?: string;
  allowCredentials?: Array<{ id: string; type?: PublicKeyCredentialType; transports?: AuthenticatorTransport[] }>;
  userVerification?: UserVerificationRequirement;
  extensions?: AuthenticationExtensionsClientInputs;
}

/** 把后端下发的注册参数转成 navigator.credentials.create 的 publicKey */
export function prepareCreationOptions(options: ServerCreationOptions): PublicKeyCredentialCreationOptions {
  return {
    ...options,
    challenge: base64UrlToBuffer(options.challenge),
    user: {
      id: base64UrlToBuffer(options.user?.id ?? ''),
      name: options.user?.name ?? '',
      displayName: options.user?.displayName ?? options.user?.name ?? '',
    },
    excludeCredentials: (options.excludeCredentials ?? []).map((item) => ({
      ...item,
      id: base64UrlToBuffer(item.id),
    })),
  } as PublicKeyCredentialCreationOptions;
}

/** 把后端下发的登录参数转成 navigator.credentials.get 的 publicKey */
export function prepareRequestOptions(options: ServerRequestOptions): PublicKeyCredentialRequestOptions {
  return {
    ...options,
    challenge: base64UrlToBuffer(options.challenge),
    allowCredentials: (options.allowCredentials ?? []).map((item) => ({
      ...item,
      id: base64UrlToBuffer(item.id),
    })),
  } as PublicKeyCredentialRequestOptions;
}

/**
 * 把 WebAuthn 抛出的 DOMException 收敛成可解释的原因。
 *
 * 浏览器抛出的英文原文（"The operation either timed out or was not allowed"）对
 * 管理员等于没说：他看到的只有一个一闪而过的错误提示，然后以为按钮没反应。
 * 这里只做分类，文案与处置建议由调用方按语言给。
 */
export type WebAuthnFailure = 'insecure' | 'unsupported' | 'noCredential' | 'cancelled' | 'timeout' | 'unknown';

export function classifyWebAuthnFailure(error: unknown): WebAuthnFailure {
  const name = (error as { name?: string } | null)?.name ?? '';

  if (typeof window !== 'undefined' && window.isSecureContext === false) {
    // 非 https（且非 localhost）时浏览器直接拒绝，与用户操作无关
    return 'insecure';
  }

  switch (name) {
    case 'NotAllowedError':
      // 浏览器把「没有匹配的通行密钥 / 用户取消 / 验证超时」都塞进这一个名字，
      // 无法区分；提示里三条都写上，比只说「失败」有用
      return 'noCredential';
    case 'AbortError':
      return 'cancelled';
    case 'TimeoutError':
      return 'timeout';
    case 'NotSupportedError':
    case 'SecurityError':
      return 'unsupported';
    default:
      return 'unknown';
  }
}
