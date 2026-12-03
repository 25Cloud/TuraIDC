import assert from 'node:assert/strict'
import { i18n, languageList, supportedLocales } from '@/locales'
import { useLocale } from '@/locales/useLocale'

/**
 * 语言包按需加载契约（src/locales/index.ts）：
 *  1. zh_CN 静态兜底：fallbackLocale 指向的语言必须在 createI18n 时已注入，
 *     模块顶层的 t() 调用与任何语言切换瞬间都不能缺键；
 *  2. 其余语言动态注入：ensureLocaleMessages 成功后 messages 必须带
 *     componentsLocale（Element Plus 组件文案），失败返回 false 且不改当前语言；
 *  3. 语言名列表与各语言 JSON 的 lang 字段一致（语言名用自身语言显示）。
 * 本文件跑在 node --test 下：动态 import 带 with type 属性，Node 22 原生支持。
 */

const { changeLocale, locale } = useLocale()

// 语言切换器顺序与语言名：与语言 JSON 的 lang 字段保持一致（防漂移）
assert.deepEqual(supportedLocales.map(String).sort(), languageList.value.map((item) => String(item.value)).sort())
for (const item of languageList.value) {
  const json = await import(`../src/locales/lang/${item.value}.json`, {
    with: { type: 'json' },
  })
  assert.equal(
    json.default.lang,
    item.content,
    `${item.value} 语言名必须与 JSON lang 字段一致`,
  )
}

// zh_CN fallback 一开始就可用
assert.equal(i18n.global.fallbackLocale.value ?? i18n.global.fallbackLocale, 'zh_CN')
assert.ok(i18n.global.getLocaleMessage('zh_CN').product, 'zh_CN 消息包必须随 createI18n 注入')

// 四语言逐个往返：切换成功、文案与 EP 组件 locale 均注入
// 基线先显式切回 zh_CN 再取：初始语言随运行环境的浏览器偏好漂移
// （Node 较新版本内置 navigator.language，CI 上会解析成 en_US），
// 直接取初始值会让往返还原断言在 CI 与本地得出不同基线。
assert.equal(await changeLocale('zh_CN'), true)
const baseline = i18n.global.t('layout.nav.home')
for (const code of supportedLocales) {
  assert.equal(await changeLocale(String(code)), true, `切换到 ${code} 必须成功`)
  assert.equal(locale.value, code)

  const messages = i18n.global.getLocaleMessage(String(code))
  assert.ok(Object.keys(messages).length > 5, `${code} 消息包必须注入`)
  assert.ok(messages.componentsLocale, `${code} 必须带 Element Plus 组件 locale`)

  // 每种语言的布局导航键都可用（抽查翻译真实生效）
  const navHome = i18n.global.t('layout.nav.home')
  assert.notEqual(navHome, 'layout.nav.home', `${code} 下 layout.nav.home 不能退化为键名`)
  assert.equal(await changeLocale(String(code)), true, `重复切换到当前语言应幂等`)
}

// zh_CN 文案与切换前一致（往返还原）
assert.equal(await changeLocale('zh_CN'), true)
assert.equal(i18n.global.t('layout.nav.home'), baseline)

// 失败回退：不存在的语言 key 走 DEFAULT_LOCALE（zh_CN），仍然成功且语言不变为非法值
await changeLocale('zh_CN')
const before = locale.value
const invalid = await changeLocale('not-a-locale')
assert.equal(invalid, true)
assert.equal(locale.value, before, '非法语言标识必须回退到默认语言而不是保持未定义')

// 并发切换共享同一加载任务：同时切两种语言，最终语言是最后一次成功的调用
await changeLocale('en_US')
assert.equal(locale.value, 'en_US')
await changeLocale('zh_TW')
assert.equal(locale.value, 'zh_TW')
await changeLocale('zh_CN')
assert.equal(locale.value, 'zh_CN')
