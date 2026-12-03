/**
 * 展示层「转义 HTML」兜底解析回归测试
 * 运行: node --experimental-strip-types ./tests/rich-text.test.mjs
 */
import assert from 'node:assert/strict'
import { JSDOM } from 'jsdom'

// 注入 JSDOM 的 DOMParser / Node（与 sanitizer.test.mjs 同一套做法）
const dom = new JSDOM('<!DOCTYPE html>')
globalThis.DOMParser = dom.window.DOMParser
globalThis.Node = dom.window.Node

const { resolveRichTextContent } = await import('../content/richText.ts')

// 1. 被转义的完整 HTML 文档：解码后按富文本渲染
{
  const raw = '&lt;!DOCTYPE html&gt;\n&lt;html&gt;\n&lt;head&gt;&lt;/head&gt;\n&lt;body&gt;&lt;p&gt;您好，是老站转移新站吗&lt;/p&gt;&lt;/body&gt;\n&lt;/html&gt;'
  const result = resolveRichTextContent(raw)
  assert.equal(result.isHtml, true, '转义的 HTML 文档应按富文本渲染')
  assert.equal(result.text, '', '富文本分支不再返回纯文本')
  assert.equal(result.html.includes('&lt;'), false, '渲染结果里不应残留 HTML 实体')
  assert.equal(result.html.includes('<p>您好，是老站转移新站吗</p>'), true, '应还原出正文段落')
}

// 2. 未转义的 HTML 片段同样按富文本渲染
{
  const result = resolveRichTextContent('<p>已为您重置密码</p>')
  assert.equal(result.isHtml, true)
  assert.equal(result.html, '<p>已为您重置密码</p>')
}

// 3. 纯文本原样保留
{
  const result = resolveRichTextContent('是的')
  assert.equal(result.isHtml, false)
  assert.equal(result.text, '是的')
}

// 4. markdown 文本不受影响（既有观感是原样展示）
{
  const result = resolveRichTextContent('**加粗** 与 `code`')
  assert.equal(result.isHtml, false)
  assert.equal(result.text, '**加粗** 与 `code`')
}

// 5. 转义 HTML 里的 script 必须被剥掉
{
  const result = resolveRichTextContent('&lt;div&gt;hi&lt;/div&gt;&lt;script&gt;alert(1)&lt;/script&gt;')
  assert.equal(result.isHtml, true)
  assert.equal(result.html.includes('script'), false, 'script 标签与内容都应移除')
  assert.equal(result.html.includes('alert'), false)
}

// 6. 正文里写的「&lt;tag&gt;」是说明文字，不能被当成标签吞掉
{
  const result = resolveRichTextContent('模板里填写 &lt;tag&gt; 即可')
  assert.equal(result.isHtml, false, '没有已知 HTML 标签时应按纯文本展示')
  assert.equal(result.text.includes('<tag>'), true, '转义应解码成可读文本')
}

// 7. 空输入
{
  assert.deepEqual(resolveRichTextContent(null), { isHtml: false, html: '', text: '' })
  assert.deepEqual(resolveRichTextContent('   '), { isHtml: false, html: '', text: '' })
}

// 8. 双重转义的历史数据也要还原
{
  const result = resolveRichTextContent('&amp;lt;p&amp;gt;二次转义&amp;lt;/p&amp;gt;')
  assert.equal(result.isHtml, true, '二次转义应逐层解码到可读富文本')
  assert.equal(result.html.includes('二次转义'), true)
}

console.log('rich-text 测试全部通过')