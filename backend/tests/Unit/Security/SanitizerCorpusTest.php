<?php

declare(strict_types=1);
// Copyright © 2026 Hitmux LLC.
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace Tests\Unit\Security;

use App\Support\RichHtmlSanitizer;
use App\Support\TextSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 纯函数安全边界（HTML/文本净化器）的高危对抗语料回归测试。
 *
 * 定位：毫秒级、零外部依赖，锁死解析器最容易回归的绕过载荷，
 * 而不是用高噪音的黑盒扫描器做盲扫。
 */
final class SanitizerCorpusTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function richHtmlAttackCorpus(): array
    {
        return [
            '嵌套标签重组 script' => [
                '<scr<script>ipt>alert(1)</scr</script>ipt>',
                ['<script', '</script'],
            ],
            '十六进制 HTML 实体编码 javascript 协议' => [
                '<a href="&#x6a;&#x61;&#x76;&#x61;script:alert(1)">click</a>',
                ['javascript:', 'alert(1)'],
            ],
            '十进制 HTML 实体编码 javascript 协议' => [
                '<a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(1)">click</a>',
                ['javascript:', 'alert(1)'],
            ],
            '前置空白与换行混淆 javascript 协议' => [
                "<a href=\" \r\n\tJaVa\tScRiPt:alert(1)\">click</a>",
                ['javascript:', 'alert(1)'],
            ],
            'SVG onload 向量整段移除' => [
                '<p>ok</p><svg onload="alert(1)"><desc>hidden</desc></svg>',
                ['<svg', 'onload', 'alert(1)', 'hidden'],
            ],
            'data:image/svg+xml 内嵌脚本图片' => [
                '<img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9YWxlcnQoMSk+PC9zdmc+" alt="x">',
                ['data:image/svg+xml'],
            ],
            'form/base/meta/link 危险结构标签整段移除' => [
                '<base href="https://evil.test/"><meta http-equiv="refresh" content="0;url=javascript:alert(1)"><link rel="stylesheet" href="https://evil.test/a.css"><form action="https://evil.test/steal"><input value="1"></form><p>safe</p>',
                ['<base', '<meta', '<link', '<form', 'evil.test/steal'],
            ],
            'style 内嵌 CSS expression 与 url 注入' => [
                '<style>body{background:url(javascript:alert(1))}</style><p style="color:expression(alert(1))">text</p>',
                ['<style', 'expression', 'javascript:', 'style='],
            ],
        ];
    }

    /**
     * @param  list<string>  $forbiddenFragments
     */
    #[DataProvider('richHtmlAttackCorpus')]
    public function test_rich_html_sanitizer_neutralizes_bypass_corpus(string $payload, array $forbiddenFragments): void
    {
        $output = RichHtmlSanitizer::sanitize($payload);

        foreach ($forbiddenFragments as $fragment) {
            $this->assertStringNotContainsStringIgnoringCase(
                $fragment,
                $output,
                "富文本净化后仍残留危险片段：{$fragment}"
            );
        }
    }

    public function test_text_sanitizer_strips_encoded_tags_and_control_characters(): void
    {
        $raw = "&lt;script&gt;alert(1)&lt;/script&gt;正常标题\x00\x07\x1B<b>加粗</b>";
        $cleaned = TextSanitizer::clean($raw);

        $this->assertStringNotContainsString('<script', $cleaned);
        $this->assertStringNotContainsString('<b>', $cleaned);
        $this->assertStringNotContainsString("\x00", $cleaned);
        $this->assertStringNotContainsString("\x07", $cleaned);
        $this->assertStringContainsString('正常标题', $cleaned);

        $htmlCleaned = TextSanitizer::cleanHtml('<p>第一行</p><script>evil()</script><style>body{}</style><p>第二行</p>', true);
        $this->assertStringNotContainsString('evil()', $htmlCleaned);
        $this->assertStringNotContainsString('body{}', $htmlCleaned);
        $this->assertStringContainsString("第一行\n第二行", $htmlCleaned);
    }
}
