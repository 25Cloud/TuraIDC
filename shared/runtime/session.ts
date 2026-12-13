const ACTIVITY_EVENTS = ['pointerdown', 'keydown', 'scroll', 'focus']
const ACTIVITY_TOUCH_INTERVAL_MS = 1000

export interface SessionDriverOptions {
  tokenKey: string
  lastActiveKey: string
  idleTimeoutMs?: number
  /**
   * Cookie 作用域。设置后会话信息写入 Cookie 而非 localStorage，
   * 以便在同一主域的不同子域 / 端口间共享登录态。
   * 例如生产环境传 `.coyjs.cn`，开发环境可留空（同主机不同端口的 Cookie 默认共享）。
   */
  cookieDomain?: string
}

export interface SessionDriver {
  getToken: () => string | null
  setToken: (_token: string) => void
  removeToken: () => void
  isLoggedIn: () => boolean
  isSessionExpired: () => boolean
  touchSessionActivity: () => void
  readStorageItem: (_key: string) => string
}

// 与后端 sanctum 令牌有效期（expiration=1440 分钟）对齐：Cookie 长于令牌只会在
// 过期后留下永远无效的登录态，不会有任何功能收益，反而扩大令牌泄露窗口。
const COOKIE_MAX_AGE_SECONDS = 24 * 60 * 60

/**
 * 读取同名 Cookie 的**全部**候选值。
 *
 * `document.cookie` 只给 `name=value`、不带 domain，同名 Cookie 可以有多条
 * （见 cookieDomainCandidates 的说明），需要全部拿到来做取舍。
 */
function readCookieValues(name: string): string[] {
  if (typeof document === 'undefined') {
    return []
  }

  const prefix = `${encodeURIComponent(name)}=`
  const segments = document.cookie ? document.cookie.split('; ') : []
  const values: string[] = []

  for (const segment of segments) {
    if (!segment.startsWith(prefix)) {
      continue
    }

    const value = decodeURIComponent(segment.slice(prefix.length))
    if (value) {
      values.push(value)
    }
  }

  return values
}

function readCookie(name: string) {
  return readCookieValues(name)[0] || ''
}

function writeCookie(name: string, value: string, cookieDomain?: string) {
  if (typeof document === 'undefined') {
    return
  }

  const secure = typeof window !== 'undefined' && window.location.protocol === 'https:'
  const parts = [
    `${encodeURIComponent(name)}=${encodeURIComponent(value)}`,
    'path=/',
    `max-age=${COOKIE_MAX_AGE_SECONDS}`,
    'SameSite=Lax',
  ]
  if (cookieDomain) {
    parts.push(`domain=${cookieDomain}`)
  }
  if (secure) {
    parts.push('Secure')
  }

  document.cookie = parts.join('; ')
}

function deleteCookie(name: string, cookieDomain?: string) {
  if (typeof document === 'undefined') {
    return
  }

  const parts = [
    `${encodeURIComponent(name)}=`,
    'path=/',
    'max-age=0',
    'SameSite=Lax',
  ]
  if (cookieDomain) {
    parts.push(`domain=${cookieDomain}`)
  }

  document.cookie = parts.join('; ')
}

function readStorageItem(_key: string) {
  if (typeof window === 'undefined') {
    return ''
  }

  return window.localStorage.getItem(_key) || ''
}

/**
 * 列出同一站点所有可能残留过会话的 Cookie 域。
 *
 * 为什么需要：历史构建把会话写成 host-only（域就是当前主机），现在的构建写成
 * `.主域`，于是浏览器同时留着两条同名 Cookie。`document.cookie` 不暴露 domain，
 * 读取方按浏览器顺序拿到的是**先创建的那条旧值**——拿失效令牌去校验必然 401，
 * 随后触发登出。用户看到的就是「在控制台登录了，官网右上角还是注册/登录，
 * 手动清一次 Cookie 才恢复正常」。
 *
 * 因此清理（以及写入前清理）必须把所有可能写过的域都覆盖一遍：只删配置域
 * 会把 host-only 的旧值留下，形成「清了才好、过一会又坏」的死循环。
 *
 * IP 与 localhost 没有可用的父域后缀，只返回 host-only 与配置域。
 */
function cookieDomainCandidates(primary?: string): (string | undefined)[] {
  const domains: (string | undefined)[] = [undefined]

  if (primary) {
    domains.push(primary)
  }

  const host =
    typeof window !== 'undefined' && window.location
      ? String(window.location.hostname || '')
      : ''

  if (host && !/^\d+(\.\d+)*$/.test(host) && host !== 'localhost') {
    const labels = host.split('.')
    // 至少保留两段（`25y.cn`），单段是顶级域，浏览器不接受也无法删除
    for (let index = 1; index <= labels.length - 2; index += 1) {
      const suffix = labels.slice(index).join('.')
      domains.push(suffix, `.${suffix}`)
    }
  }

  return Array.from(new Set(domains))
}

export function createSessionDriver(options: SessionDriverOptions): SessionDriver {
  const idleTimeoutMs = Number(options.idleTimeoutMs || 3 * 60 * 60 * 1000)
  const cookieDomain = options.cookieDomain || undefined

  function readSession(key: string) {
    const fromCookie = readCookie(key)
    if (fromCookie) {
      return fromCookie
    }
    // 平滑迁移：历史登录态存于 localStorage，读到后回写 Cookie
    const legacy = readStorageItem(key)
    if (legacy) {
      writeCookie(key, legacy, cookieDomain)
      window.localStorage.removeItem(key)
      return legacy
    }
    return ''
  }

  function getLastActiveAt() {
    // 同名 Cookie 可能并存多条（见 cookieDomainCandidates），这里必须取**最新**的
    // 时间戳。取第一条会拿到最旧的值，把仍在有效期内的令牌误判成空闲超时，
    // 进而 clearStoredToken() 把整套登录态（含其它子域）一起删掉。
    let latest = 0

    for (const raw of readCookieValues(options.lastActiveKey)) {
      const timestamp = Number(raw)
      if (Number.isFinite(timestamp) && timestamp > latest) {
        latest = timestamp
      }
    }

    return latest
  }

  function setLastActiveAt(timestamp = Date.now()) {
    writeCookie(options.lastActiveKey, String(timestamp), cookieDomain)
  }

  function clearStoredToken() {
    // 逐个域变体清一遍：只删配置域会留下 host-only 的旧令牌，
    // 下次仍读到它、仍 401，用户只能手动清 Cookie 才能登进去。
    for (const domain of cookieDomainCandidates(cookieDomain)) {
      deleteCookie(options.tokenKey, domain)
      deleteCookie(options.lastActiveKey, domain)
    }

    // 清理历史遗留的 localStorage 数据，避免新旧机制并存
    if (typeof window !== 'undefined') {
      window.localStorage.removeItem(options.tokenKey)
      window.localStorage.removeItem(options.lastActiveKey)
    }
  }

  function isSessionExpired() {
    const storedToken = readSession(options.tokenKey)

    if (!storedToken) {
      return false
    }

    const lastActiveAt = getLastActiveAt()

    if (!lastActiveAt) {
      setLastActiveAt()
      return false
    }

    return Date.now() - lastActiveAt >= idleTimeoutMs
  }

  function getToken() {
    const storedToken = readSession(options.tokenKey)

    if (!storedToken) {
      return null
    }

    if (isSessionExpired()) {
      clearStoredToken()
      return null
    }

    if (!getLastActiveAt()) {
      setLastActiveAt()
    }

    return storedToken
  }

  function setToken(token: string) {
    if (!token || typeof token !== 'string') {
      return
    }

    // 写入前清掉其它域上的同名旧值，保证任何时刻只有一条有效会话。
    // 并存时浏览器先返回旧值，新登录会被旧令牌的 401 立刻顶掉，
    // 表现就是「刚登录就被踢下线」。
    for (const domain of cookieDomainCandidates(cookieDomain)) {
      if (domain === cookieDomain) {
        continue
      }

      deleteCookie(options.tokenKey, domain)
      deleteCookie(options.lastActiveKey, domain)
    }

    writeCookie(options.tokenKey, token, cookieDomain)
    setLastActiveAt()
  }

  function touchSessionActivity() {
    if (!readSession(options.tokenKey)) {
      return
    }

    if (isSessionExpired()) {
      clearStoredToken()
      return
    }

    setLastActiveAt()
  }

  function removeToken() {
    clearStoredToken()
  }

  function isLoggedIn() {
    return !!getToken()
  }

  return {
    getToken,
    setToken,
    removeToken,
    isLoggedIn,
    isSessionExpired,
    touchSessionActivity,
    readStorageItem,
  }
}

const initializedTrackers = new Set<string>()
const pendingTouchTimers = new Map<string, number>()

export function initSessionActivityTracking(key: string, touch: () => void) {
  if (initializedTrackers.has(key) || typeof window === 'undefined' || typeof document === 'undefined') {
    return
  }

  const scheduleTouch = () => {
    if (pendingTouchTimers.has(key)) {
      return
    }

    const timer = window.setTimeout(() => {
      pendingTouchTimers.delete(key)
      touch()
    }, ACTIVITY_TOUCH_INTERVAL_MS)

    pendingTouchTimers.set(key, timer)
  }

  ACTIVITY_EVENTS.forEach((eventName) => {
    window.addEventListener(eventName, scheduleTouch, { passive: true })
  })

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      scheduleTouch()
    }
  })

  initializedTrackers.add(key)
}
