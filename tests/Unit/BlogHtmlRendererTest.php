<?php

namespace Tests\Unit;

use App\Support\QuestionContentRenderer as Renderer;
use PHPUnit\Framework\TestCase;

class BlogHtmlRendererTest extends TestCase
{
    public function test_text_alignment_round_trip_accepts_only_canonical_blog_text_blocks(): void
    {
        $html = '<p data-blog-align="center" style="position:fixed;color:red" onclick="bad()">Centered</p>'
            .'<h1 data-blog-align="right">Heading</h1><blockquote data-blog-align="right"><p data-blog-align="right">Quote</p></blockquote>'
            .'<p data-blog-align="left">Left</p><p data-blog-align="right">Right</p><p data-blog-align="justify">Unsupported</p>'
            .'<p data-blog-align="center; background:url(javascript:bad())">Unsafe</p><p style="text-align:center">Raw style</p>';
        $clean = Renderer::blogHtml($html);

        $this->assertSame('<p data-blog-align="center">Centered</p><h2 data-blog-align="right">Heading</h2>'
            .'<blockquote><p data-blog-align="right">Quote</p></blockquote><p>Left</p><p data-blog-align="right">Right</p><p>Unsupported</p><p>Unsafe</p><p>Raw style</p>', $clean);
        $this->assertSame($clean, Renderer::blogHtml($clean));
        $this->assertSame('Centered Heading Quote Left Right Unsupported Unsafe Raw style', Renderer::blogText($clean));
        $this->assertStringNotContainsString('data-blog-align', Renderer::communityMarkdown($html));
    }

    public function test_canonical_html_round_trip_preserves_content_but_rebuilds_untrusted_attributes(): void
    {
        $id = '01KAXXXXXXXXXXXXXXXXXXXXXX';
        $map = [$id => ['url' => '/blog/media/'.$id, 'width' => 800, 'height' => 400]];
        $html = '<h1 style="color:red">Guide</h1><table><tbody><tr><th colspan="2">Values</th></tr><tr><td rowspan="2">1</td><td>2</td></tr></tbody></table>'
            .'<p><a href="https://example.com" onclick="bad()">Link</a> <span data-blog-math="inline" data-latex="x &lt; y">old markup</span></p>'
            .'<div data-blog-math="block" data-latex="\\frac{1}{2}"></div>'
            .'<figure data-blog-image="'.$id.'"><img src="javascript:bad()" alt="&quot; onerror=&quot;bad()"><figcaption>Graph &amp; axes</figcaption></figure>'
            .'<div data-blog-youtube="dQw4w9WgXcQ"><iframe src="https://evil.test"></iframe></div>';
        $clean = Renderer::blogHtml($html, $map);
        $this->assertSame($clean, Renderer::blogHtml($clean, $map));
        $this->assertStringContainsString('<h2>Guide</h2>', $clean);
        $this->assertStringContainsString('colspan="2"', $clean);
        $this->assertStringContainsString('data-latex="x &lt; y"', $clean);
        $this->assertStringContainsString('<figcaption>Graph &amp; axes</figcaption>', $clean);
        $this->assertStringContainsString('width="800"', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);
        $this->assertStringNotContainsString('iframe', $clean);
        $this->assertStringNotContainsString('style=', $clean);
        $this->assertStringContainsString('rel="nofollow noopener noreferrer"', $clean);
        $this->assertSame([$id], Renderer::blogMediaIds($clean));
        $this->assertSame('Guide Values 1 2 Link Graph & axes', Renderer::blogText($clean));
    }

    public function test_active_content_and_unsafe_urls_cannot_escape_the_blog_allowlist(): void
    {
        $html = '<script>alert(1)</script><style>body{}</style><svg><script>bad()</script></svg><math><mtext>bad</mtext></math>'
            .'<form><input value="spoof"></form><img src="https://evil.test/track" onerror="bad()">'
            .'<p class="fixed"><a href="java&#x73;cript:alert(1)">A</a><a href="//evil.test">B</a><a href="/\\evil.test">C</a></p>'
            .'<div data-blog-youtube="&quot; onclick=&quot;bad"></div><figure data-blog-image="foreign"><img src="/evil"></figure>'
            .'<span data-blog-math="inline" data-latex="&quot;&gt;&lt;img src=x onerror=bad()&gt;"></span>';
        $clean = Renderer::blogHtml($html);
        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('<img', $clean);
        $this->assertStringNotContainsString('href=', $clean);
        $this->assertStringNotContainsString('data-blog-youtube', $clean);
        $this->assertStringNotContainsString('class=', $clean);
        $this->assertStringContainsString('&lt;img', $clean);
        $this->assertSame($clean, Renderer::blogHtml($clean));
    }

    public function test_legacy_conversion_keeps_latex_and_heading_hierarchy_without_changing_forum_policy(): void
    {
        $markdown = "# Main\n\n## Detail\n\nInline \$x\\% + \\frac{1}{2}\$ and block \\[x^2\\].\n\n![graph](https://example.com/image.png)";
        $clean = Renderer::blogEditorHtml($markdown);
        $this->assertStringContainsString('<h2>Main</h2>', $clean);
        $this->assertStringContainsString('<h3>Detail</h3>', $clean);
        $this->assertStringContainsString('data-blog-math="inline"', $clean);
        $this->assertStringContainsString('data-blog-math="block"', $clean);
        $this->assertStringContainsString('\\frac{1}{2}', $clean);
        $forum = Renderer::communityMarkdown($markdown);
        $this->assertStringNotContainsString('<img', $forum);
        $this->assertStringNotContainsString('data-blog-math', $forum);
        $this->assertStringContainsString('latex-pending', $forum);
    }
}
