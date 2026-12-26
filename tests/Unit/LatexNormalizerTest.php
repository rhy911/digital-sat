<?php

namespace Tests\Unit;

use App\Support\LatexNormalizer;
use PHPUnit\Framework\TestCase;

class LatexNormalizerTest extends TestCase
{
    public function test_it_rewrites_legacy_escapes_inside_math_only(): void
    {
        $stored = 'Costs $$\\\$40$$ after a $$25\\\%$$ cut and $10\\\%$ tax. Code `$$\\\$99$$` and prose \\\ stay untouched.';

        $this->assertSame(
            'Costs $$\$40$$ after a $$25\%$$ cut and $10\%$ tax. Code `$$\\\$99$$` and prose \\\ stay untouched.',
            LatexNormalizer::rewriteStoredContent($stored)
        );
    }

    public function test_rewriting_stored_content_is_idempotent(): void
    {
        $once = LatexNormalizer::rewriteStoredContent('$$\\\$40$$ and $$\begin{cases}a\\\\\b\end{cases}$$');

        $this->assertSame($once, LatexNormalizer::rewriteStoredContent($once));
        $this->assertSame('$$\$40$$ and $$\begin{cases}a\\\\b\end{cases}$$', $once);
    }

    public function test_it_does_not_write_displaystyle_back_into_storage(): void
    {
        $this->assertSame('$$\frac{a}{b}$$', LatexNormalizer::rewriteStoredContent('$$\frac{a}{b}$$'));
        $this->assertSame('\displaystyle \frac{a}{b}', LatexNormalizer::normalizeMath('\frac{a}{b}'));
    }

    public function test_it_leaves_plain_latex_and_empty_content_alone(): void
    {
        $this->assertSame('$$50\%$$', LatexNormalizer::rewriteStoredContent('$$50\%$$'));
        $this->assertSame('No math here.', LatexNormalizer::rewriteStoredContent('No math here.'));
        $this->assertSame('', LatexNormalizer::rewriteStoredContent(''));
        $this->assertSame('', LatexNormalizer::rewriteStoredContent(null));
    }

    public function test_it_converts_inline_double_dollars_while_preserving_display_blocks(): void
    {
        $this->assertSame(
            'Solve for $x$ when $x + 1 = 2$.',
            LatexNormalizer::convertInlineDoubleDollars('Solve for $$x$$ when $$ x + 1 = 2 $$.')
        );

        $this->assertSame(
            '<td>$1$</td><td>$2$</td>',
            LatexNormalizer::convertInlineDoubleDollars('<td>$$1$$</td><td>$$2$$</td>')
        );

        // Choices force single-line standalone formulas inline.
        $this->assertSame(
            '$2$',
            LatexNormalizer::convertInlineDoubleDollars('$$2$$', true)
        );
        $this->assertSame(
            '$$2$$',
            LatexNormalizer::convertInlineDoubleDollars('$$2$$', false)
        );

        // Genuine display blocks (including trailing punctuation) remain $$.
        $standalone = "Given:\n\n$$3x + 4y = 26$$\n\nFind \$x\$.";
        $this->assertSame($standalone, LatexNormalizer::convertInlineDoubleDollars($standalone));

        $standaloneComma = "Given:\n\n$$3x + 4y = 26$$,\n\nfind \$x\$.";
        $this->assertSame($standaloneComma, LatexNormalizer::convertInlineDoubleDollars($standaloneComma));

        $aligned = "$$\n\\begin{aligned}\n&x = 1 \\\\\n&y = 2\n\\end{aligned}\n$$";
        $this->assertSame($aligned, LatexNormalizer::convertInlineDoubleDollars($aligned));

        // Code spans, trailing odd backslash, unescaped inner $, and digit-followed remain untouched.
        foreach (['`$$x$$`', '$$x \ $$', '$$\text{Cost } $50$$', 'Value $$x$$2 items.'] as $keep) {
            $this->assertSame($keep, LatexNormalizer::convertInlineDoubleDollars($keep), $keep);
        }

        // Idempotent on re-run.
        $once = LatexNormalizer::convertInlineDoubleDollars('Find $$x$$ and $$y$$.');
        $this->assertSame('Find $x$ and $y$.', $once);
        $this->assertSame($once, LatexNormalizer::convertInlineDoubleDollars($once));
    }
}
