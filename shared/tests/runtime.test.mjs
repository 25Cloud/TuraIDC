import assert from 'node:assert/strict'

import { deriveInitials } from '../runtime/branding.ts'
import { createSessionDriver } from '../runtime/session.ts'

assert.equal(deriveInitials('图拉云'), '图拉')
assert.equal(deriveInitials('Cloud Union'), 'CU')

const storage = new Map()
// 每条 Cookie 记成 { key, value, domain }，domain 为空串表示 host-only。
// 真实浏览器允许同名 Cookie 按不同 domain 并存，document.cookie 会把它们
// 按顺序全部列出、且不暴露 domain —— 这正是「读到旧值就 401」的故障形态，
// 用 Map<key, value> 表达不出来，必须用能存多条的对象数组。
const jar = []
const cookieWrites = []

const documentMock = {}
Object.defineProperty(documentMock, 'cookie', {
  get() {
    return jar
      .map(
        (item) =>
          `${encodeURIComponent(item.key)}=${encodeURIComponent(item.value)}`,
      )
      .join('; ')
  },
  set(value) {
    cookieWrites.push(String(value))
    const [pair, ...parts] = String(value).split('; ')
    const [rawKey, rawValue = ''] = pair.split('=')
    const key = decodeURIComponent(rawKey)
    const domainPart = parts.find((part) => part.startsWith('domain='))
    // 删除与写入都只作用于同域那一条，与浏览器行为一致：
    // 「只删配置域、host-only 旧值留下来」就是靠这个语义复现的。
    const domain = domainPart ? domainPart.slice('domain='.length) : ''
    const maxAgePart = parts.find((part) => part.startsWith('max-age='))
    const sameSlot = (item) => item.key === key && item.domain === domain
    const dropSameSlot = () => {
      for (let index = jar.length - 1; index >= 0; index -= 1) {
        if (sameSlot(jar[index])) {
          jar.splice(index, 1)
        }
      }
    }
    if (maxAgePart === 'max-age=0') {
      dropSameSlot()
      return
    }
    dropSameSlot()
    jar.push({ key, value: decodeURIComponent(rawValue), domain })
  },
})

global.window = {
  location: { protocol: 'http:', hostname: '' },
  localStorage: {
    getItem(key) {
      return storage.get(key) || null
    },
    setItem(key, value) {
      storage.set(key, String(value))
    },
    removeItem(key) {
      storage.delete(key)
    },
  },
}
global.document = documentMock

const driver = createSessionDriver({
  tokenKey: 'token',
  lastActiveKey: 'active_at',
  idleTimeoutMs: 60_000,
})

driver.setToken('abc')
assert.equal(driver.getToken(), 'abc')
assert.equal(driver.isLoggedIn(), true)
assert.equal(cookieWrites.at(-1).includes('Secure'), false)
driver.removeToken()
assert.equal(driver.getToken(), null)

global.window.location.protocol = 'https:'
driver.setToken('secure-token')
assert.equal(cookieWrites.at(-1).includes('Secure'), true)

// 同名 Cookie 跨域并存：历史构建写的 host-only 旧令牌，与现在写入 .主域 的新令牌
// 同时存在。浏览器先返回旧的，于是校验 401、触发登出——用户侧表现就是
// 「在控制台登录了，官网顶栏仍显示注册/登录，手动清一次 Cookie 才正常」。
global.window.location.hostname = 'idc.25y.cn'
jar.length = 0
jar.push({ key: 'token', value: 'stale-token', domain: '' })
jar.push({ key: 'active_at', value: '1', domain: '' })
jar.push({ key: 'token', value: 'fresh-token', domain: '.25y.cn' })
jar.push({ key: 'active_at', value: String(Date.now()), domain: '.25y.cn' })

const crossDomainDriver = createSessionDriver({
  tokenKey: 'token',
  lastActiveKey: 'active_at',
  idleTimeoutMs: 60_000,
  cookieDomain: '.25y.cn',
})

// 1) 空闲判定取最新时间戳：不能因为先读到 host-only 的旧值就误判超时，
//    否则 clearStoredToken() 会把其它子域的登录态一起删掉。
assert.equal(crossDomainDriver.isSessionExpired(), false)

// 2) 写入前清掉其它域：新登录后只应剩一条令牌，且落在配置域上。
crossDomainDriver.setToken('new-token')
const tokenRecords = jar.filter((item) => item.key === 'token')
assert.equal(tokenRecords.length, 1)
assert.equal(tokenRecords[0].value, 'new-token')
assert.equal(tokenRecords[0].domain, '.25y.cn')

// 3) 登出要把所有域变体清干净，否则旧值继续遮蔽新值，形成「清了才好」的死循环。
jar.push({ key: 'token', value: 'leftover', domain: '' })
crossDomainDriver.removeToken()
assert.equal(jar.filter((item) => item.key === 'token').length, 0)
assert.equal(jar.filter((item) => item.key === 'active_at').length, 0)

delete global.window
delete global.document

console.log('shared runtime tests passed')
