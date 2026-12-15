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
