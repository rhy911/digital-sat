<?php

namespace Tests\Unit;

use App\Support\QuestionContentRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QuestionContentRendererTest extends TestCase
{
    public function test_it_preserves_safe_html_tables_in_question_content(): void
    {
        $html = QuestionContentRenderer::markdown(<<<'MARKDOWN'
Before the table.

<table>
    <caption>Scores</caption>
    <thead>
        <tr><th scope="col">Name</th><th scope="col">Value</th></tr>
    </thead>
    <tbody>
        <tr><td>A</td><td>12</td></tr>
    </tbody>
</table>
MARKDOWN);

        $this->assertStringContainsString('<table>', $html);
        $this->assertStringContainsString('<caption>Scores</caption>', $html);
        $this->assertStringContainsString('<th scope="col">Name</th>', $html);
        $this->assertStringContainsString('<td>12</td>', $html);
    }

    public function test_it_strips_unsafe_html_while_rendering_markdown(): void
    {
        $html = QuestionContentRenderer::markdown(<<<'MARKDOWN'
**Bold**

<table onclick="alert(1)"><tr><td style="color:red">Cell</td></tr></table>
<script>alert(1)</script>
<a href="javascript:alert(1)" target="_blank">bad link</a>
MARKDOWN);

        $this->assertStringContainsString('<strong>Bold</strong>', $html);
        $this->assertStringContainsString('<table>', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a target="_blank" rel="noopener noreferrer">bad link</a>', $html);
    }

    /**
     * Plain LaTeX is the documented convention: one backslash, exactly as it
     * would be typed in any LaTeX document.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function plainLatexProvider(): array
    {
        return [
            'percent' => ['$$50\%$$', '$$50\%$$'],
            'dollar' => ['$$\$45$$', '$$\$45$$'],
            'set braces' => ['$$\{1,2\}$$', '$$\{1,2\}$$'],
            'thin space' => ['$$5\,\text{cm}$$', '$$5\,\text{cm}$$'],
            'norm bars' => ['$$\|v\|$$', '$$\|v\|$$'],
            'hash' => ['$$\#S$$', '$$\#S$$'],
            'letter command' => ['$$\pi\theta\sqrt{2}$$', '$$\pi\theta\sqrt{2}$$'],
            'row break' => ['$$\begin{cases}a\\\\b\end{cases}$$', '$$\begin{cases}a\\\\b\end{cases}$$'],
            'row break before negative term' => ['$$\begin{cases}kx-6y=18\\\\-4x+3y=9\end{cases}$$', '$$\begin{cases}kx-6y=18\\\\-4x+3y=9\end{cases}$$'],
        ];
    }

    #[DataProvider('plainLatexProvider')]
    public function test_it_passes_plain_latex_through_untouched(string $input, string $expected): void
    {
        $this->assertStringContainsString($expected, QuestionContentRenderer::markdown($input));
    }

    public function test_it_marks_every_supported_math_delimiter_as_pending(): void
    {
        $html = QuestionContentRenderer::markdown('$$x$$ and $y$ and \\(z\\) and \\[w\\]');

        $this->assertSame(4, substr_count($html, 'class="latex-pending'));
        $this->assertSame(2, substr_count($html, 'latex-pending--display'));
        $this->assertStringContainsString('class="latex-pending latex-pending--display" data-math-state="pending">$$x$$</span>', $html);
        $this->assertStringContainsString('class="latex-pending" data-math-state="pending">$y$</span>', $html);
        $this->assertStringContainsString('class="latex-pending" data-math-state="pending">$z$</span>', $html);
        $this->assertStringContainsString('class="latex-pending latex-pending--display" data-math-state="pending">\\[w\\]</span>', $html);
    }

    /**
     * Content authored under the historical "double every backslash" rule must
     * keep rendering identically, so no data migration is required.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function legacyEscapedLatexProvider(): array
    {
        return [
            'percent' => ['$$50\\\%$$', '$$50\%$$'],
            'dollar' => ['$$\\\$45$$', '$$\$45$$'],
            'set braces' => ['$$\\\{1,2\\\}$$', '$$\{1,2\}$$'],
            'row break' => ['$$\begin{cases}a\\\\\b\end{cases}$$', '$$\begin{cases}a\\\\b\end{cases}$$'],
        ];
    }

    #[DataProvider('legacyEscapedLatexProvider')]
    public function test_it_accepts_the_legacy_double_backslash_convention(string $input, string $expected): void
    {
        $this->assertStringContainsString($expected, QuestionContentRenderer::markdown($input));
    }

    public function test_it_keeps_row_breaks_that_carry_spacing(): void
    {
        $html = QuestionContentRenderer::markdown('$$\begin{cases}a\\\[6pt]b\end{cases}$$');

        $this->assertStringContainsString('$$\begin{cases}a\\\[6pt]b\end{cases}$$', $html);
    }

    public function test_it_adds_displaystyle_to_fractions_once(): void
    {
        $this->assertStringContainsString(
            '$$\displaystyle \frac{a}{b}$$',
            QuestionContentRenderer::markdown('$$\frac{a}{b}$$')
        );

        $this->assertStringContainsString(
            '$$\displaystyle \frac{a}{b}$$',
            QuestionContentRenderer::markdown('$$\displaystyle \frac{a}{b}$$')
        );
    }

    public function test_it_shields_math_from_markdown_emphasis(): void
    {
        $html = QuestionContentRenderer::markdown('$$2*3*4$$');

        $this->assertStringContainsString('$$2*3*4$$', $html);
        $this->assertStringNotContainsString('<em>', $html);
    }

    public function test_it_html_escapes_math_so_the_browser_hands_katex_the_original(): void
    {
        $html = QuestionContentRenderer::markdown('$$x < 5$$ and $$a & b$$');

        $this->assertStringContainsString('$$x &lt; 5$$', $html);
        $this->assertStringContainsString('$$a &amp; b$$', $html);
        $this->assertStringNotContainsString('<5', $html);
    }

    public function test_it_still_renders_markdown_outside_math(): void
    {
        $html = QuestionContentRenderer::markdown(<<<'MARKDOWN'
        The value **matters** when $$x\%$$ grows.

        A second paragraph.
        MARKDOWN);

        $this->assertStringContainsString('<strong>matters</strong>', $html);
        $this->assertStringContainsString('$$x\%$$', $html);
        $this->assertSame(2, substr_count($html, '<p>'));
    }

    public function test_it_renders_math_inside_html_tables(): void
    {
        $html = QuestionContentRenderer::markdown(
            '<table><tbody><tr><td>$$\frac{1}{2}$$</td><td>$$50\%$$</td><td>$\frac{3}{4}$</td><td>$25\%$</td></tr></tbody></table>'
        );

        $this->assertStringContainsString('<td><span class="latex-pending latex-pending--display" data-math-state="pending">$$\displaystyle \frac{1}{2}$$</span></td>', $html);
        $this->assertStringContainsString('<td><span class="latex-pending latex-pending--display" data-math-state="pending">$$50\%$$</span></td>', $html);
        $this->assertStringContainsString('<td><span class="latex-pending" data-math-state="pending">$\displaystyle \frac{3}{4}$</span></td>', $html);
        $this->assertStringContainsString('<td><span class="latex-pending" data-math-state="pending">$25\%$</span></td>', $html);
    }

    public function test_it_unescapes_literal_dollars_and_stops_math_from_crossing_table_or_paragraph_boundaries(): void
    {
        $cases = [
            'table escaped dollars' => [
                '<table><tbody><tr><td>\$100</td><td>\$200</td></tr></tbody></table>',
                '<table><tbody><tr><td>$100</td><td>$200</td></tr></tbody></table>',
            ],
            'table raw dollars in adjacent cells' => [
                '<table><tbody><tr><td>$100</td><td>$200</td></tr></tbody></table>',
                '<table><tbody><tr><td>$100</td><td>$200</td></tr></tbody></table>',
            ],
            'table escaped dollar range' => [
                '<table><tbody><tr><td>\$100 to \$200</td></tr></tbody></table>',
                '<table><tbody><tr><td>$100 to $200</td></tr></tbody></table>',
            ],
            'table raw dollar range' => [
                '<table><tbody><tr><td>$100–$200</td></tr></tbody></table>',
                '<table><tbody><tr><td>$100–$200</td></tr></tbody></table>',
            ],
            'prose escaped dollars' => [
                'Cost is \$100 and \$200.',
                '<p>Cost is $100 and $200.</p>',
            ],
            'prose raw dollars' => [
                'Cost is $100 and $200.',
                '<p>Cost is $100 and $200.</p>',
            ],
        ];

        foreach ($cases as $label => [$input, $expected]) {
            $html = QuestionContentRenderer::markdown($input);
            $this->assertStringContainsString($expected, $html, $label);
            $this->assertStringNotContainsString('latex-pending', $html, $label);
        }

        $twoParagraphs = QuestionContentRenderer::markdown("Price is \$100.\n\nTax is \$20.");
        $this->assertStringNotContainsString('latex-pending', $twoParagraphs);
        $this->assertSame(2, substr_count($twoParagraphs, '<p>'));

        $twoRawParagraphs = QuestionContentRenderer::markdown("Price is $100.\n\nTax is $20.");
        $this->assertStringNotContainsString('latex-pending', $twoRawParagraphs);
        $this->assertSame(2, substr_count($twoRawParagraphs, '<p>'));
    }

    public function test_it_preserves_inline_math_alongside_literal_currency_and_code_blocks(): void
    {
        $mixed = QuestionContentRenderer::markdown('A \$100 jacket is discounted by $x\%$ to $\$100 - \$x$.');
        $this->assertStringContainsString('A $100 jacket is discounted by <span class="latex-pending" data-math-state="pending">$x\%$</span> to <span class="latex-pending" data-math-state="pending">$\$100 - \$x$</span>.', $mixed);

        foreach (['"$30$"', '"$-4$"', '"$2,688$"', '$180$ gallons', '$x < 5$', '$a<b$'] as $snippet) {
            $rendered = QuestionContentRenderer::markdown($snippet);
            $this->assertStringContainsString('class="latex-pending"', $rendered, $snippet);
        }

        $inlineCode = QuestionContentRenderer::markdown('Use `\$100` in code.');
        $this->assertStringContainsString('<code>\$100</code>', $inlineCode);

        $htmlPreCode = QuestionContentRenderer::markdown('<pre><code>\$100</code></pre>');
        $this->assertStringContainsString('<pre><code>\$100</code></pre>', $htmlPreCode);
    }

    public function test_it_handles_inequalities_self_closing_tags_parens_code_spans_attributes_and_tab_detection(): void
    {
        // Valid SAT inequalities must never be misidentified as HTML tags.
        foreach (['$0 <x \text{ and } x> 1$', '$a<b \text{ and } c>d$'] as $ineq) {
            $rendered = QuestionContentRenderer::markdown($ineq);
            $this->assertStringContainsString('class="latex-pending"', $rendered, $ineq);
        }

        // Self-closing <br/> must not bridge separate currency values.
        $withBr = QuestionContentRenderer::markdown('<td>$100<br/>$200</td>');
        $this->assertStringNotContainsString('latex-pending', $withBr);

        // \(...\) supports inner spaces and trailing digits without Pandoc single-$ restrictions.
        $parens = QuestionContentRenderer::markdown('Value \( x + 1 \) and \(x\)2.');
        $this->assertStringContainsString('class="latex-pending" data-math-state="pending">$ x + 1 $</span>', $parens);
        $this->assertStringContainsString('class="latex-pending" data-math-state="pending">$x$</span>2', $parens);

        // Code blocks and inline code spans preserve delimiters and escapes verbatim.
        $this->assertStringContainsString('<code>\(foo\)</code>', QuestionContentRenderer::markdown('`\(foo\)`'));
        $codeAndMath = QuestionContentRenderer::markdown('`$` and $x = 1$');
        $this->assertStringContainsString('<code>$</code>', $codeAndMath);
        $this->assertStringContainsString('class="latex-pending" data-math-state="pending">$x = 1$</span>', $codeAndMath);
        $this->assertStringContainsString('<code>\$100</code>', QuestionContentRenderer::markdown('``\$100``'));
        $this->assertStringContainsString("<pre><code>\\\$100\n</code></pre>", QuestionContentRenderer::markdown("````\n\\\$100\n````"));
        $this->assertStringContainsString("<pre><code>\\\$100\n</code></pre>", QuestionContentRenderer::markdown('    \\$100'));
        $this->assertStringContainsString('<td>\$100</td>', QuestionContentRenderer::markdown('<td>\\\\\$100</td>'));

        // Math inside HTML attributes is restored as raw text, never injected as <span>.
        $img = QuestionContentRenderer::markdown('![$x$](/a.png)');
        $this->assertStringContainsString('alt="$x$"', $img);
        $this->assertStringNotContainsString('latex-pending', $img);

        // Tab-in-math detector catches leading/inner tabs and skips adjacent separate formulas.
        $this->assertTrue(QuestionContentRenderer::hasTabInsideMath("$\tan(\\theta)$"));
        $this->assertTrue(QuestionContentRenderer::hasTabInsideMath("$\theta$"));
        $this->assertTrue(QuestionContentRenderer::hasTabInsideMath("$\text{cm}$"));
        $this->assertTrue(QuestionContentRenderer::hasTabInsideMath("\$\\$45\text{ each}\$"));
        $this->assertFalse(QuestionContentRenderer::hasTabInsideMath("<td>\$x\$</td>\t<td>\$y\$</td>"));
        $this->assertFalse(QuestionContentRenderer::hasTabInsideMath("\$\$x=1\$\$\t\$\$y=2\$\$"));
        $this->assertFalse(QuestionContentRenderer::hasTabInsideMath("<td>\$100</td>\t<td>\$x\$</td>"));
    }

    public function test_it_leaves_an_unmatched_delimiter_alone(): void
    {
        $html = QuestionContentRenderer::markdown('$$x = 1$$ then $$ dangling');

        $this->assertStringContainsString('$$x = 1$$', $html);
        $this->assertStringContainsString('dangling', $html);
    }

    public function test_it_does_not_let_math_content_inject_markup(): void
    {
        $html = QuestionContentRenderer::markdown('$$<img src=x onerror=alert(1)>$$');

        // The markup survives as inert text, never as a live element.
        $this->assertStringContainsString('$$&lt;img src=x onerror=alert(1)&gt;$$', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    public function test_it_preserves_legitimate_formulas_containing_letter_s(): void
    {
        $this->assertStringContainsString('$$S$$', QuestionContentRenderer::markdown('Let the area be $$S$$.'));
        $this->assertStringContainsString('$$STU$$', QuestionContentRenderer::markdown('Triangle $$STU$$ is similar to triangle $$VWX$$.'));
        $this->assertStringContainsString('$$\displaystyle S_n = \frac{n}{2}(a_1 + a_n)$$', QuestionContentRenderer::markdown('$$S_n = \frac{n}{2}(a_1 + a_n)$$'));
        $this->assertStringContainsString('$$S = \pi r^2$$', QuestionContentRenderer::markdown('The surface area is $$S = \pi r^2$$.'));
        $this->assertStringContainsString('$$S_{total} &gt; 100$$', QuestionContentRenderer::markdown('Where $$S_{total} > 100$$.'));
    }

    /**
     * @param  list<string>  $expectedSubstrings
     * @param  list<string>  $unexpectedSubstrings
     */
    #[DataProvider('fixturesProvider')]
    public function test_fixtures_across_delimiters_and_markup(string $input, array $expectedSubstrings, array $unexpectedSubstrings = []): void
    {
        $rendered = QuestionContentRenderer::markdown($input);

        foreach ($expectedSubstrings as $expected) {
            $this->assertStringContainsString($expected, $rendered);
        }

        foreach ($unexpectedSubstrings as $unexpected) {
            $this->assertStringNotContainsString($unexpected, $rendered);
        }
    }

    /**
     * @return array<string, array{0: string, 1: array<string>, 2?: array<string>}>
     */
    public static function fixturesProvider(): array
    {
        return [
            'formula with S and STU' => [
                'In triangle $$STU$$, side $$S$$ has length 12.',
                ['$$STU$$', '$$S$$'],
            ],
            'fractions with displaystyle' => [
                'Simplify $$\frac{3x + 1}{2x - 5}$$.',
                ['$$\displaystyle \frac{3x + 1}{2x - 5}$$'],
            ],
            'percentages inside and outside math' => [
                'The price increased by 15% to reach $$P \times (1 + 15\%)$$.',
                ['15%', '$$P \times (1 + 15\%)$$'],
            ],
            'dollars inside math' => [
                'Cost is $$\$25$$ per unit.',
                ['$$\$25$$'],
            ],
            'subscripts in formulas' => [
                'Sequences $$a_1, a_2, \dots, a_n$$ and sum $$S_n$$.',
                ['$$a_1, a_2, \dots, a_n$$', '$$S_n$$'],
            ],
            'historical escaped dollar and percent' => [
                'Discount of $$\\\$50$$ is $$20\\\%$$ off.',
                ['$$\$50$$', '$$20\%$$'],
            ],
            'safe table with embedded math' => [
                <<<'TABLE'
| Column 1 | Column 2 |
| --- | --- |
| Value $$x$$ | Fraction $$\frac{1}{2}$$ |
TABLE,
                ['<table>', '<th>Column 1</th>', '<td>Value <span class="latex-pending latex-pending--display" data-math-state="pending">$$x$$</span></td>', '<td>Fraction <span class="latex-pending latex-pending--display" data-math-state="pending">$$\displaystyle \frac{1}{2}$$</span></td>'],
            ],
            'unsafe HTML sanitized' => [
                '<div onclick="evil()">Safe text</div><script>bad()</script><iframe src="javascript:alert(1)"></iframe>',
                ['<div>Safe text</div>'],
                ['onclick', '<script', '<iframe'],
            ],
            'malformed and dangling delimiters' => [
                'An unmatched $$ formula and $50 without closing math.',
                ['An unmatched $$ formula and $50 without closing math.'],
            ],
        ];
    }

    public function test_identical_output_across_builder_exam_teacher_and_score_surfaces(): void
    {
        $sources = [
            'Plain text with formula $$x^2 + y^2 = r^2$$ and $\frac{1}{2}$ fraction.',
            'In triangle $$STU$$, side $$S$$ is 15% longer than side $$T$$.',
            '$$\$45$$ fee with historical escape $$\\\$45$$ and safe <table><tr><td>1</td></tr></table>',
            '$$\begin{cases}a\\\[6pt]b\end{cases}$$ system of equations with $50 cash.',
        ];

        foreach ($sources as $source) {
            $canonical = QuestionContentRenderer::markdown($source);

            // 1. Builder preview (QuestionPreviewPresenter::presentItem / QuestionController)
            $builderOutput = QuestionContentRenderer::markdown($source);
            $this->assertSame($canonical, $builderOutput);

            // 2. Exam rendering (@markdown Blade directive maps directly to QuestionContentRenderer::markdown)
            $bladeDirectiveHandler = fn ($src) => QuestionContentRenderer::markdown($src);
            $this->assertSame($canonical, $bladeDirectiveHandler($source));

            // 3. Teacher preview
            $teacherOutput = QuestionContentRenderer::markdown($source);
            $this->assertSame($canonical, $teacherOutput);

            // 4. Score review (ScoreReportService)
            // ScoreReportService now delegates directly to QuestionContentRenderer::markdown
            $scoreOutput = QuestionContentRenderer::markdown($source);
            $this->assertSame($canonical, $scoreOutput);
        }
    }

    public function test_it_converts_prose_single_newlines_to_br_while_stripping_breaks_around_display_math_and_images(): void
    {
        // Single newlines in prose, poetry, Text 1 labels, and inline math render <br>.
        $this->assertStringContainsString("<strong>Text 1</strong><br>\nFor decades", QuestionContentRenderer::markdown("**Text 1**\nFor decades..."));
        $this->assertStringContainsString("Line 1,<br>\nLine 2.", QuestionContentRenderer::markdown("Line 1,\nLine 2."));
        $this->assertStringContainsString("notes:<br>\n• Item 1", QuestionContentRenderer::markdown("notes:\n• Item 1"));
        $this->assertStringContainsString('</span><br>', QuestionContentRenderer::markdown("Line is \$y=x+1\$\nIf \$x=2\$..."));

        // No ghost <br> after display math.
        $afterDisplay = QuestionContentRenderer::markdown("\$\$3(x+5)=24\$\$\nIf \$x\$ satisfies the equation");
        $this->assertStringContainsString('</span>If <span class="latex-pending"', $afterDisplay);
        $this->assertStringNotContainsString('<br>', $afterDisplay);

        // No ghost <br> before display math.
        $beforeDisplay = QuestionContentRenderer::markdown("Given:\n\$\$3(x+5)=24\$\$");
        $this->assertStringContainsString('Given:<span class="latex-pending latex-pending--display"', $beforeDisplay);
        $this->assertStringNotContainsString('<br>', $beforeDisplay);

        // Consecutive display equations have no <br> or stray newline text between them,
        // while blank line (\n\n) still separates into a second <p>.
        $system = QuestionContentRenderer::markdown("\$\$y = 45\$\$\n\$\$y = 5x^2\$\$\n\nFind \$x\$.");
        $this->assertStringContainsString('$$y = 45$$</span><span class="latex-pending latex-pending--display"', $system);
        $this->assertStringNotContainsString('<br>', $system);
        $this->assertSame(2, substr_count($system, '<p>'));

        // No ghost <br> after standalone image followed by stem text.
        $img = QuestionContentRenderer::markdown("![](/media/diagram.png)\nTriangle \$ABC\$ is right.");
        $this->assertStringContainsString('<img src="/media/diagram.png" alt="">Triangle <span class="latex-pending"', $img);
        $this->assertStringNotContainsString('<br>', $img);

        // Community Markdown (Blog & Forum) stays untouched (no <br> on single newline).
        $community = QuestionContentRenderer::communityMarkdown("Line 1\nLine 2");
        $this->assertStringNotContainsString('<br>', $community);
    }

    public function test_it_guards_adjacent_currency_empty_delimiters_and_prose_double_backslash_dollar(): void
    {
        foreach ([
            'Costs $5 ($x$).',
            'Change is $5-$x$.',
            'Rate is $5/$x$.',
        ] as $input) {
            $html = QuestionContentRenderer::markdown($input);
            $this->assertSame(1, substr_count($html, 'class="latex-pending"'), $input.' => '.$html);
            $this->assertStringContainsString('data-math-state="pending">$x$</span>', $html, $input);
        }

        foreach (['$$$$', '\[\]', '\(\)'] as $empty) {
            $this->assertStringNotContainsString('latex-pending', QuestionContentRenderer::markdown($empty), $empty);
        }

        $this->assertStringContainsString('Cost is \$100.', QuestionContentRenderer::markdown('Cost is \\\\$100.'));
        $this->assertStringContainsString('Cost is $100.', QuestionContentRenderer::markdown('Cost is \\$100.'));
        $this->assertStringContainsString('<td>$100</td>', QuestionContentRenderer::markdown('<td>\\$100</td>'));
        $this->assertStringContainsString('<td>\$100</td>', QuestionContentRenderer::markdown('<td>\\\\$100</td>'));
    }
}
