import assert from 'node:assert/strict'
import { localeConfigKey } from '@/locales'
import { useLocale } from '@/locales/useLocale'

const { changeLocale, locale } = useLocale()
await changeLocale('zh_CN')

const {
  buildSeoLandingPages,
  getSeoLandingPageByPath,
} = await import('../src/data/seoLandingPages.js')
// 每次调用按当前语言实时构建（getter 化文案），测试固定在 zh_CN 下取一次
const seoLandingPages = buildSeoLandingPages()
const {
  buildSeoLandingRouteMeta,
  buildSeoLandingStructuredData,
  listSeoLandingSitemapRoutes,
  seoLandingMetaPages,
} = await import('../src/data/seoLandingMeta.js')

assert.equal(locale.value, 'zh_CN', '测试语言环境必须钉死为 zh_CN')

// 语言切换后文案 getter 应取到新语言（切回 zh_CN 还原由上方钉死保证）
{
  const enMeta = await import('../src/data/seoLandingMeta.js')
  await changeLocale('en_US')
  const enTitle = enMeta.seoLandingMetaPages[0].title
  assert.notEqual(enTitle, seoLandingPages[0].title, '切换语言后 meta title 必须跟随')
  await changeLocale('zh_CN')
  assert.equal(enMeta.seoLandingMetaPages[0].title, seoLandingPages[0].title, '切回中文后 meta title 必须还原')
}


const expectedPaths = [
  '/cloud-server',
  '/hong-kong-server',
  '/us-server',
  '/high-defense-server',
  '/cloud-pc',
]

// 内容数据（hero/features/scenarios 等全量文案）保留在 seoLandingPages.js，
// 由懒加载落地页组件引入，不进 entry chunk
assert.deepEqual(seoLandingPages.map((page) => page.path), expectedPaths)
assert.equal(new Set(seoLandingPages.map((page) => page.path)).size, seoLandingPages.length)

for (const page of seoLandingPages) {
  assert.equal(getSeoLandingPageByPath(page.path)?.slug, page.slug)
  assert.ok(page.description.includes(page.keyword), `${page.path} description should include keyword`)
  assert.ok(page.keywords.includes(page.keyword), `${page.path} keywords should include keyword`)
  assert.ok(page.hero?.title.includes(page.keyword), `${page.path} hero title should include keyword`)
  assert.ok(page.features.length >= 3, `${page.path} should expose feature content`)
  assert.ok(page.scenarios.length >= 3, `${page.path} should expose scenario content`)
  assert.ok(page.faqs.length >= 3, `${page.path} should expose FAQ content`)
}

// 路由 meta 数据（轻量，进入 entry）拆分在 seoLandingMeta.js，路径与内容数据保持一致
assert.deepEqual(seoLandingMetaPages.map((page) => page.path), expectedPaths)
assert.equal(seoLandingMetaPages.length, seoLandingPages.length)

for (const page of seoLandingMetaPages) {
  assert.equal(getSeoLandingPageByPath(page.path)?.slug, page.slug)
  assert.ok(page.description.includes(page.keyword), `${page.path} description should include keyword`)
  assert.ok(page.keywords.includes(page.keyword), `${page.path} keywords should include keyword`)
  assert.ok(page.heroTitle.includes(page.keyword), `${page.path} meta heroTitle should include keyword`)
  assert.ok(page.heroSummary, `${page.path} meta heroSummary should be present`)

  const meta = buildSeoLandingRouteMeta(page)
  // meta 的文案字段必须是函数形态：getter 会被 vue-router 的 meta 合并
  // （Object.assign）立即求值钉死成静态值，函数引用才能保留到 route.meta
  assert.equal(typeof meta.title, 'function')
  assert.equal(typeof meta.description, 'function')
  assert.equal(typeof meta.keywords, 'function')
  assert.equal(meta.title(), page.title)
  assert.equal(meta.description(), page.description)
  assert.equal(meta.keywords(), page.keywords)
  assert.equal(meta.canonical, page.path)
  assert.equal(meta.seoLandingPath, page.path)
  assert.equal(typeof meta.structuredData, 'function')

  // 站点名由运行时配置注入，未传时不得出现任何写死品牌
  const structuredData = buildSeoLandingStructuredData(page, 'https://www.example.com', {
    siteName: '星辰云',
    siteLogo: 'https://www.example.com/uploads/logo.png',
  })
  assert.ok(Array.isArray(structuredData), `${page.path} structured data should be an array`)

  const organization = structuredData.find((item) => item['@type'] === 'Organization')
  const website = structuredData.find((item) => item['@type'] === 'WebSite')
  const webpage = structuredData.find((item) => item['@type'] === 'WebPage')

  assert.ok(organization, `${page.path} should expose Organization JSON-LD`)
  assert.ok(website, `${page.path} should expose WebSite JSON-LD`)
  assert.ok(webpage, `${page.path} should expose WebPage JSON-LD`)
  assert.ok(structuredData.some((item) => item['@type'] === 'BreadcrumbList'), `${page.path} should expose BreadcrumbList JSON-LD`)

  assert.equal(organization.name, '星辰云', `${page.path} Organization name should use site config`)
  assert.equal(organization.logo, 'https://www.example.com/uploads/logo.png')
  assert.equal(website.name, '星辰云')
  assert.equal(webpage.name, `星辰云 - ${page.title}`)
}

// 未注入站点名时不应凭空造出 Organization / WebSite（避免写出空 name 的结构化数据）
{
  const structuredData = buildSeoLandingStructuredData(seoLandingMetaPages[0], 'https://www.example.com')
  assert.ok(structuredData.every((item) => item['@type'] !== 'Organization'))
  assert.ok(structuredData.every((item) => item['@type'] !== 'WebSite'))
  assert.equal(structuredData[0]['@type'], 'WebPage')
  assert.equal(structuredData[0].name, seoLandingMetaPages[0].title)
}

// SEO 动态渲染会把站点配置注入 window，结构化数据应直接复用它
{
  global.window = {
    __CW_SITE_CONFIG__: {
      site_name: '星辰云',
      site_logo: 'https://www.example.com/uploads/logo.png',
    },
  }
  try {
    const [organization] = buildSeoLandingStructuredData(seoLandingMetaPages[0], 'https://www.example.com')
    assert.equal(organization['@type'], 'Organization')
    assert.equal(organization.name, '星辰云')
    assert.equal(organization.logo, 'https://www.example.com/uploads/logo.png')
  } finally {
    delete global.window
  }
}

const sitemapRoutes = listSeoLandingSitemapRoutes()
assert.deepEqual(sitemapRoutes.map((route) => route.path), expectedPaths)

for (const route of sitemapRoutes) {
  assert.ok(route.title)
  assert.ok(route.description)
  assert.ok(route.keywords)
  assert.match(route.priority, /^0\.\d$/)
  assert.match(route.changefreq, /^(daily|weekly|monthly)$/)
  assert.equal(typeof route.structuredData, 'function')
}

console.log('seoLandingPages tests passed')

// 结构化数据的 inLanguage 必须按传入语言映射成 BCP-47（此前写死 zh-CN，
// 英文/繁中页面的 JSON-LD 声明的语言是错的）
{
  const page = seoLandingPages[0];

  // 默认 zh-CN
  for (const node of buildSeoLandingStructuredData(page)) {
    if (node.inLanguage !== undefined) {
      assert.equal(node.inLanguage, 'zh-CN', '未传语言时 inLanguage 应回落 zh-CN')
    }
  }

  // 四语言映射（下划线与连字符两种写法都要认）
  const expectations = [
    ['en_US', 'en-US'],
    ['en-US', 'en-US'],
    ['zh_TW', 'zh-TW'],
    ['zh_HK', 'zh-HK'],
    ['zh_CN', 'zh-CN'],
  ]
  for (const [input, expected] of expectations) {
    const webPage = buildSeoLandingStructuredData(page, undefined, {}, input)
      .find((node) => node['@type'] === 'WebPage')
    assert.equal(
      webPage.inLanguage,
      expected,
      `inLanguage 应把 ${input} 映射为 ${expected}`,
    )
  }

  // 非法值回落 zh-CN，不下发非法 language tag
  const fallback = buildSeoLandingStructuredData(page, undefined, {}, 'fr-FR')
    .find((node) => node['@type'] === 'WebPage')
  assert.equal(fallback.inLanguage, 'zh-CN', '未支持语言应回落 zh-CN')
}
