<?php

namespace App\Support;

/**
 * Normalizes the LaTeX inside `$$...$$` spans of question content.
 *
 * Question content used to be rendered by passing the whole string through
 * CommonMark before KaTeX. CommonMark treats `\` + ASCII punctuation as an
 * escape and eats the backslash, so authors were told to double it: `\\%`
 * reached KaTeX as `\%`. Commands followed by a letter (`\frac`, `\pi`) never
 * needed doubling, which left two conflicting conventions in the database.
 *
 * QuestionContentRenderer now hides math spans from CommonMark entirely, so
 * plain LaTeX is the rule going forward. This class keeps the legacy spelling
 * working by collapsing it back to plain LaTeX at render time — both
 * conventions produce identical output, and no data migration is required.
 *
 * The same normalization is reusable offline (see the content:normalize-latex
 * command) to rewrite stored content to a single convention.
 */
class LatexNormalizer
{
    /**
     * Genuine single-backslash LaTeX math punctuation escapes and spacing
     * commands (`\%`, `\$`, `\{`, `\}`, `\_`, `\#`, `\,`, `\;`, `\:`, `\!`,
     * `\|`) that legacy CommonMark content doubled.
     *
     * Excludes characters like `-`, `+`, `(`, `[`, `*`, `&` that legitimately
     * follow a LaTeX row break (`\\-4x`, `\\[6pt]`, `\\*`, `\\&`) so row
     * breaks are never collapsed to a single backslash.
     */
    private const LEGACY_ESCAPED_PUNCTUATION = '%${}_#,;:!|';

    /**
     * Render-time normalization of a single math span (delimiters stripped).
     */
    public static function normalizeMath(string $math): string
    {
        return self::ensureDisplayStyle(self::collapseLegacyEscapes($math));
    }

    /**
     * Rewrite stored content from the legacy double-backslash convention to
     * plain LaTeX inside both `$$...$$` and single `$...$` spans, leaving
     * prose and Markdown code blocks untouched.
     *
     * Deliberately does NOT add `\displaystyle`: the renderer supplies that on
     * the fly, so writing it back would churn rows without changing output.
     * Running this twice is a no-op.
     */
    public static function rewriteStoredContent(?string $content): string
    {
        if ($content === null || $content === '' || ! str_contains($content, '$')) {
            return (string) $content;
        }

        $pattern = '/'
            .QuestionContentRenderer::MARKDOWN_CODE_PATTERN
            .'|(?<![\\\\$])\$\$(?P<dd>.+?)\$\$'
            .'|'.QuestionContentRenderer::INLINE_MATH_PATTERN
            .'/is';

        return preg_replace_callback(
            $pattern,
            function (array $matches): string {
                if (($matches['code_fence'] ?? '') !== '' || ($matches['code_tick'] ?? '') !== '') {
                    return $matches[0];
                }

                if (isset($matches['dd']) && $matches['dd'] !== '') {
                    return '$$'.self::collapseLegacyEscapes($matches['dd']).'$$';
                }

                return '$'.self::collapseLegacyEscapes($matches['sd'] ?? '').'$';
            },
            $content
        ) ?? $content;
    }

    /**
     * Convert legacy inline `$$...$$` spans to single `$...$` while leaving
     * code blocks, genuine display blocks, and unsafe edge cases untouched.
     */
    public static function convertInlineDoubleDollars(?string $content, bool $forceInlineSingleLine = false): string
    {
        if ($content === null || $content === '' || ! str_contains($content, '$$')) {
            return (string) $content;
        }

        $unsafeBodyPattern = '/\\\\begin\{(?:aligned|align\*?|cases|array|p?b?v?B?V?matrix|gather\*?|equation\*?|split)\}|(?<!\\\\)(?:\\\\\\\\)*\\\\$|(?<!\\\\)(?:\\\\\\\\)*\$|'.QuestionContentRenderer::HTML_TAG_PATTERN.'/i';
        $pattern = '/'.QuestionContentRenderer::MARKDOWN_CODE_PATTERN.'|(?<![\\\\$])\$\$(?P<dd>.*?)\$\$/is';

        return preg_replace_callback(
            $pattern,
            function (array $matches) use ($content, $forceInlineSingleLine, $unsafeBodyPattern): string {
                $fullMatch = $matches[0][0];
                if (($matches['code_fence'][0] ?? '') !== '' || ($matches['code_tick'][0] ?? '') !== '') {
                    return $fullMatch;
                }

                $offset = (int) $matches[0][1];
                $body = (string) $matches['dd'][0];
                $trimmed = trim($body);
                $endOffset = $offset + strlen($fullMatch);
                $beforeSlice = substr($content, 0, $offset);
                $lineStart = strrpos($beforeSlice, "\n");
                $beforeLine = $lineStart === false ? $beforeSlice : substr($beforeSlice, $lineStart + 1);

                if (
                    $trimmed === ''
                    || strpbrk($body, "\r\n") !== false
                    || preg_match($unsafeBodyPattern, $trimmed) === 1
                    || ($endOffset < strlen($content) && (ctype_digit($content[$endOffset]) || $content[$endOffset] === '$'))
                    || (preg_match_all('/(?<![\\\\$])\$(?!\$)/', $beforeLine) % 2) === 1
                ) {
                    return $fullMatch;
                }

                if (
                    ! $forceInlineSingleLine
                    && preg_match('/(?:^|\n)[ \t]*\z/', $beforeSlice) === 1
                    && preg_match('/\A[ \t.,;:]*(\r?\n|\z)/', substr($content, $endOffset)) === 1
                ) {
                    return $fullMatch;
                }

                return '$'.$trimmed.'$';
            },
            $content,
            -1,
            $count,
            PREG_OFFSET_CAPTURE
        ) ?? $content;
    }

    /**
     * Rewrite the historical double-backslash spelling to plain LaTeX.
     *
     *   `\\%` `\\$` `\\{`  -> `\%` `\$` `\{`   (legacy escaped punctuation)
     *   `\\\` and longer   -> `\\`             (legacy row break)
     *   `\\` + letter      -> `\\`             (already a real row break)
     *   `\\[`              -> unchanged        (row break with spacing)
     */
    private static function collapseLegacyEscapes(string $math): string
    {
        return preg_replace_callback('/(\\\\{2,})(.?)/s', function (array $matches): string {
            $run = $matches[1];
            $next = $matches[2];

            if ($next === '[') {
                return $run.$next;
            }

            if (strlen($run) >= 3) {
                return '\\\\'.$next;
            }

            if ($next !== '' && str_contains(self::LEGACY_ESCAPED_PUNCTUATION, $next)) {
                return '\\'.$next;
            }

            return $run.$next;
        }, $math) ?? $math;
    }

    /**
     * Fractions render cramped without `\displaystyle`, so the guide used to
     * require authors to type it by hand. Add it for them instead.
     */
    private static function ensureDisplayStyle(string $math): string
    {
        if (! str_contains($math, '\frac') || str_contains($math, '\displaystyle')) {
            return $math;
        }

        return '\displaystyle '.ltrim($math);
    }
}
