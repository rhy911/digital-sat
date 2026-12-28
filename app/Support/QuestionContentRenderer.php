<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Str;

class QuestionContentRenderer
{
    private const BLOCKED_ELEMENTS = [
        'script',
        'style',
        'iframe',
        'object',
        'embed',
        'form',
        'input',
        'button',
        'select',
        'textarea',
        'link',
        'meta',
    ];

    private const ALLOWED_ELEMENTS = [
        'a',
        'blockquote',
        'br',
        'caption',
        'code',
        'col',
        'colgroup',
        'del',
        'div',
        'em',
        'h1',
        'h2',
        'h3',
        'h4',
        'h5',
        'h6',
        'hr',
        'i',
        'img',
        'li',
        'ol',
        'p',
        'pre',
        's',
        'span',
        'strong',
        'sub',
        'sup',
        'table',
        'tbody',
        'td',
        'tfoot',
        'th',
        'thead',
        'tr',
        'u',
        'ul',
    ];

    private const GLOBAL_ATTRIBUTES = [
        'aria-hidden',
        'aria-label',
        'class',
        'title',
    ];

    private const ATTRIBUTES_BY_ELEMENT = [
        'a' => ['href', 'target', 'rel'],
        'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'table' => ['summary'],
        'th' => ['abbr', 'align', 'colspan', 'headers', 'rowspan', 'scope'],
        'td' => ['align', 'colspan', 'headers', 'rowspan'],
        'col' => ['span'],
        'colgroup' => ['span'],
    ];

    private const URL_ATTRIBUTES = ['href', 'src'];

    /**
     * Closing tags and known HTML elements (including self-closing `<br/>`),
     * avoiding false matches on math inequalities like `$0 <x \text{ and } x> 1$`.
     */
    public const HTML_TAG_PATTERN = '<(?:\/[a-zA-Z][a-zA-Z0-9]*\s*|(?:table|thead|tbody|tfoot|tr|td|th|caption|colgroup|col|div|span|ul|ol|li|h[1-6]|blockquote|pre|code|br|hr|img|strong|em|sub|sup|del)(?:\s+[^<>\\\\{}\r\n]*)?\s*\/?)>';

    /**
     * Markdown fenced code blocks and inline code spans (matched verbatim so
     * math delimiters and literal escapes inside code are never rewritten).
     */
    public const MARKDOWN_CODE_PATTERN = '(?P<code_fence>`{3,}|~{3,})[\s\S]*?(?P=code_fence)|(?P<code_tick>`+)(?!`)(?:(?!\r?\n\s*\r?\n).)+?(?<!`)(?P=code_tick)(?!`)';

    /**
     * Single-`$` inline math span (shared with `LatexNormalizer`). Guards prevent
     * crossing blank lines/HTML tags or bridging currency into adjacent math
     * (e.g. `Costs $5 ($x$).`, `$5-$x$`, `$5/$x$`).
     */
    public const INLINE_MATH_PATTERN = '(?<![\\\\$])\$(?!\$|\s|\d[\d,.]*[\-\/–—]\$)(?P<sd>(?:\\\\\\\\|\\\\\$|\\\\(?![\\\\$])|(?!\r?\n\s*\r?\n|'.self::HTML_TAG_PATTERN.')[^$\\\\])+?)(?<![\s(\[{])\$(?!\$|\d)';

    public static function markdown(?string $content): string
    {
        // Math is pulled out before CommonMark runs: CommonMark treats `\` +
        // punctuation as an escape and would silently eat the backslash of
        // `\%`, `\$`, `\{` or a `\\` row break. Authors write plain LaTeX and
        // KaTeX receives it verbatim.
        [$source, $mathSpans] = self::extractMathSpans($content ?? '');

        $html = Str::markdown(QuestionMediaUrl::normalizeMarkdown($source), [
            'html_input' => 'allow',
            'allow_unsafe_links' => false,
            'renderer' => [
                'soft_break' => "<br>\n",
            ],
        ]);

        return self::sanitizeDom($html, false, 2, $mathSpans);
    }

    /**
     * Render untrusted community Markdown (Blog & Forum) with raw HTML stripped,
     * images removed, headings shifted below the page H1, and math spans
     * restored safely inside text nodes for client-side KaTeX rendering.
     */
    public static function communityMarkdown(?string $content, int $minHeadingLevel = 2): string
    {
        [$source, $mathSpans] = self::extractMathSpans($content ?? '');

        $html = Str::markdown($source, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);

        return self::sanitizeDom($html, true, max(1, min(6, $minHeadingLevel)), $mathSpans);
    }

    private static function blogDocument(string $html): DOMDocument
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $document;
    }

    /** @return list<string> */
    public static function blogMediaIds(string $html): array
    {
        $ids = [];
        foreach (self::blogDocument($html)->getElementsByTagName('figure') as $figure) {
            if ($figure->hasAttribute('data-blog-image')) {
                $ids[] = $figure->getAttribute('data-blog-image');
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Rebuild untrusted Blog HTML into a fresh DOM. Media URLs come only from
     * authorized records supplied by the caller, never from author HTML.
     *
     * @param  array<string, array{url: string, width: int, height: int}>  $media
     */
    public static function blogHtml(?string $html, array $media = []): string
    {
        $source = self::blogDocument($html ?? '');
        $output = new DOMDocument('1.0', 'UTF-8');
        $root = $output->createElement('div');
        $output->appendChild($root);
        $body = $source->getElementsByTagName('body')->item(0);
        if ($body) {
            self::appendBlogChildren($output, $root, $body, $media);
        }

        return implode('', array_map(fn (DOMNode $node) => $output->saveHTML($node), iterator_to_array($root->childNodes)));
    }

    /** @param array<string, array{url: string, width: int, height: int}> $media */
    private static function appendBlogChildren(DOMDocument $document, DOMNode $target, DOMNode $source, array $media): void
    {
        foreach ($source->childNodes as $child) {
            if ($child instanceof DOMText) {
                $target->appendChild($document->createTextNode($child->nodeValue ?? ''));

                continue;
            }
            if (! $child instanceof DOMElement) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, array_merge(self::BLOCKED_ELEMENTS, ['svg', 'math', 'template', 'noscript', 'video', 'audio']), true)) {
                continue;
            }
            if ($tag === 'figure' && $child->hasAttribute('data-blog-image')) {
                $id = $child->getAttribute('data-blog-image');
                if (! isset($media[$id])) {
                    continue;
                }
                $figure = $document->createElement('figure');
                $figure->setAttribute('data-blog-image', $id);
                $image = $document->createElement('img');
                $image->setAttribute('src', $media[$id]['url']);
                $image->setAttribute('alt', mb_substr($child->getElementsByTagName('img')->item(0)?->getAttribute('alt') ?? '', 0, 500));
                $image->setAttribute('width', (string) $media[$id]['width']);
                $image->setAttribute('height', (string) $media[$id]['height']);
                $image->setAttribute('loading', 'lazy');
                $figure->appendChild($image);
                $captions = $child->getElementsByTagName('figcaption');
                $caption = $captions->length > 0 ? trim($captions->item(0)->textContent) : '';
                if ($caption !== '') {
                    $element = $document->createElement('figcaption');
                    $element->appendChild($document->createTextNode(mb_substr($caption, 0, 2000)));
                    $figure->appendChild($element);
                }
                $target->appendChild($figure);

                continue;
            }
            if (in_array($tag, ['span', 'div'], true) && $child->hasAttribute('data-blog-math')) {
                $type = $child->getAttribute('data-blog-math') === 'block' ? 'block' : 'inline';
                $latex = $child->getAttribute('data-latex');
                if (trim($latex) !== '' && mb_strlen($latex) <= 10000) {
                    $element = $document->createElement($type === 'block' ? 'div' : 'span');
                    $element->setAttribute('data-blog-math', $type);
                    $element->setAttribute('data-latex', $latex);
                    $element->appendChild($document->createTextNode($latex));
                    $target->appendChild($element);
                }

                continue;
            }
            if ($tag === 'div' && $child->hasAttribute('data-blog-youtube')) {
                $id = $child->getAttribute('data-blog-youtube');
                if (preg_match('/\A[A-Za-z0-9_-]{11}\z/', $id) === 1) {
                    $element = $document->createElement('div');
                    $element->setAttribute('data-blog-youtube', $id);
                    $target->appendChild($element);
                }

                continue;
            }
            $allowed = ['p', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ul', 'ol', 'li', 'a', 'blockquote', 'pre', 'code', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'sup', 'sub'];
            if (! in_array($tag, $allowed, true)) {
                // Standalone images and their remote URLs are never admitted.
                if ($tag !== 'img') {
                    self::appendBlogChildren($document, $target, $child, $media);
                }

                continue;
            }
            $tag = match ($tag) {
                'h1' => 'h2', 'b' => 'strong', 'i' => 'em', default => $tag
            };
            $element = $document->createElement($tag);
            if (in_array($tag, ['p', 'h2', 'h3', 'h4', 'h5', 'h6'], true) && in_array($child->getAttribute('data-blog-align'), ['center', 'right'], true)) {
                $element->setAttribute('data-blog-align', $child->getAttribute('data-blog-align'));
            }
            if ($tag === 'a') {
                $url = trim($child->getAttribute('href'));
                if ($child->hasAttribute('href') && $url !== '' && self::isSafeUrl($url) && ! preg_match('/[\x00-\x20\\\\]/', $url)) {
                    $element->setAttribute('href', $url);
                    self::sanitizeAttributes($element, true, []);
                }
            }
            if (in_array($tag, ['td', 'th'], true)) {
                foreach (['colspan', 'rowspan'] as $attribute) {
                    $value = (int) $child->getAttribute($attribute);
                    if ($value > 1 && $value <= 100) {
                        $element->setAttribute($attribute, (string) $value);
                    }
                }
            }
            if ($tag === 'ol' && (int) $child->getAttribute('start') > 1) {
                $element->setAttribute('start', (string) ((int) $child->getAttribute('start')));
            }
            self::appendBlogChildren($document, $element, $child, $media);
            $target->appendChild($element);
        }
    }

    public static function blogText(string $html): string
    {
        $document = self::blogDocument($html);
        // Empty math/video placeholders are content, but not reading-time markup.
        foreach (iterator_to_array($document->getElementsByTagName('*')) as $element) {
            if ($element->hasAttribute('data-blog-math') || $element->hasAttribute('data-blog-youtube')) {
                $element->parentNode?->removeChild($element);
            }
        }
        $text = preg_replace('/<\/(?:p|h[1-6]|li|blockquote|tr|td|th|figcaption)>|<br\s*\/?\s*>/i', ' ', $document->saveHTML() ?: '');

        return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
    }

    public static function blogEditorHtml(string $markdown): string
    {
        $document = self::blogDocument(self::communityMarkdown($markdown));
        foreach (iterator_to_array($document->getElementsByTagName('span')) as $span) {
            if (! str_contains($span->getAttribute('class'), 'latex-pending')) {
                continue;
            }
            $literal = $span->textContent;
            $block = str_starts_with($literal, '$$') || str_starts_with($literal, '\\[');
            $delimiter = $block ? 2 : 1;
            $span->setAttribute('data-blog-math', $block ? 'block' : 'inline');
            $span->setAttribute('data-latex', substr($literal, $delimiter, -$delimiter));
        }

        return self::blogHtml($document->saveHTML() ?: '');
    }

    /**
     * Swap supported math spans for inert tokens so CommonMark cannot reinterpret
     * their delimiters, keeping normalized LaTeX aside for restoration.
     *
     * @return array{0: string, 1: array<string, array{rendered: string, display: bool, raw: string}>}
     */
    private static function extractMathSpans(string $content): array
    {
        if (! str_contains($content, '$') && ! str_contains($content, '\\[') && ! str_contains($content, '\\(')) {
            return [$content, []];
        }

        $nonce = bin2hex(random_bytes(8));
        $spans = [];
        $index = 0;

        $pattern = '/'
            .self::MARKDOWN_CODE_PATTERN
            .'|(?<![\\\\$])\$\$(?P<dd>.+?)\$\$'
            .'|(?<![\\\\$])\\\\\[(?P<br>.+?)\\\\\]'
            .'|(?<![\\\\$])\\\\\((?P<pr>.+?)\\\\\)'
            .'|'.self::INLINE_MATH_PATTERN
            .'/is';

        $replaced = preg_replace_callback(
            $pattern,
            function (array $matches) use ($nonce, &$spans, &$index): string {
                if (($matches['code_fence'] ?? '') !== '' || ($matches['code_tick'] ?? '') !== '') {
                    return $matches[0];
                }

                $token = 'mathspan'.$nonce.'i'.$index.'end';
                $index++;

                [$open, $close, $body, $display] = match (true) {
                    ($matches['dd'] ?? '') !== '' => ['$$', '$$', $matches['dd'], true],
                    ($matches['br'] ?? '') !== '' => ['\\[', '\\]', $matches['br'], true],
                    ($matches['pr'] ?? '') !== '' => ['$', '$', $matches['pr'], false],
                    default => ['$', '$', $matches['sd'] ?? '', false],
                };

                $spans[$token] = [
                    'rendered' => $open.LatexNormalizer::normalizeMath($body).$close,
                    'display' => $display,
                    'raw' => $matches[0],
                ];

                return $token;
            },
            $content
        );

        return [$replaced ?? $content, $spans];
    }

    /**
     * Detect a literal tab inside any math span (including leading/trailing `\t`
     * produced by unescaped JSON like `"$\tan(\theta)$"` or `"$\text{cm}$"`),
     * while ignoring tabs between separate formulas or outside code blocks.
     */
    public static function hasTabInsideMath(string $content): bool
    {
        if (! str_contains($content, "\t") || (! str_contains($content, '$') && ! str_contains($content, '\\[') && ! str_contains($content, '\\('))) {
            return false;
        }

        // Single-$ guards exclude only ASCII space (not \t) so leading/trailing tabs
        // created by unescaped JSON \t escapes are caught as inside math.
        $pattern = '/'
            .self::MARKDOWN_CODE_PATTERN
            .'|(?<!\\\\)(?:\\\\\\\\)*\$\$.+?\$\$'
            .'|(?<!\\\\)(?:\\\\\\\\)*\\\\\[.+?\\\\\]'
            .'|(?<!\\\\)(?:\\\\\\\\)*\\\\\(.+?\\\\\)'
            .'|(?<![\\\\$])\$(?!\$| )(?:\\\\\\\\|\\\\\$|\\\\(?![\\\\$])|(?!\r?\n\s*\r?\n|'.self::HTML_TAG_PATTERN.')[^$\\\\])+?(?<![ (\[{])\$(?!\$|\d)'
            .'/is';

        if (! preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
            return false;
        }

        foreach ($matches as $match) {
            if (($match['code_fence'] ?? '') !== '' || ($match['code_tick'] ?? '') !== '') {
                continue;
            }

            if (str_contains($match[0], "\t")) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, array{rendered: string, display: bool, raw: string}>  $mathSpans
     */
    private static function sanitizeDom(
        string $html,
        bool $community = false,
        int $minHeadingLevel = 2,
        array $mathSpans = [],
    ): string {
        if (! class_exists(DOMDocument::class)) {
            $fallback = Str::markdown(strip_tags($html), [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
            ]);

            return $mathSpans !== [] ? self::restoreMathText($fallback, $mathSpans) : $fallback;
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="UTF-8"><div data-question-content-root="1">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );

        $root = $document->documentElement;
        if (! $root) {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);

            return '';
        }

        $headingShift = 0;
        if ($community) {
            $minHeadingFound = self::findMinHeadingLevel($root);
            if ($minHeadingFound !== null && $minHeadingFound < $minHeadingLevel) {
                $headingShift = $minHeadingLevel - $minHeadingFound;
            }
        }

        self::sanitizeChildren($document, $root, $community, $headingShift, $mathSpans);
        if (! $community) {
            self::stripBreaksAroundBlockInlineElements($root);
        }

        $clean = '';
        foreach ($root->childNodes as $child) {
            $clean .= $document->saveHTML($child);
        }

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $clean;
    }

    private static function isBlockInlineElement(?DOMNode $node): bool
    {
        if (! $node instanceof DOMElement) {
            return false;
        }

        $tag = strtolower($node->tagName);

        return $tag === 'img' || ($tag === 'span' && str_contains($node->getAttribute('class'), 'latex-pending--display'));
    }

    /**
     * Remove a single CommonMark soft-break `<br>` (and surrounding whitespace
     * nodes) immediately before or after display math / images so block-like
     * elements never produce a blank "ghost" line underneath or above them.
     */
    private static function stripBreaksAroundBlockInlineElements(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if (in_array(strtolower($child->tagName), ['code', 'pre'], true)) {
                continue;
            }

            if (! self::isBlockInlineElement($child)) {
                self::stripBreaksAroundBlockInlineElements($child);

                continue;
            }

            foreach (['previousSibling', 'nextSibling'] as $dir) {
                $wsNodes = [];
                $cursor = $child->$dir;
                while ($cursor instanceof DOMText && trim($cursor->nodeValue ?? '') === '') {
                    $wsNodes[] = $cursor;
                    $cursor = $cursor->$dir;
                }

                if ($cursor instanceof DOMElement && strtolower($cursor->tagName) === 'br') {
                    foreach ($wsNodes as $ws) {
                        $ws->parentNode?->removeChild($ws);
                    }
                    $pastBr = $cursor->$dir;
                    $cursor->parentNode?->removeChild($cursor);
                    if ($pastBr instanceof DOMText) {
                        $pastBr->nodeValue = $dir === 'previousSibling'
                            ? rtrim($pastBr->nodeValue ?? '', "\r\n")
                            : ltrim($pastBr->nodeValue ?? '', "\r\n");
                    }
                } elseif ($dir === 'nextSibling' && self::isBlockInlineElement($cursor)) {
                    foreach ($wsNodes as $ws) {
                        $ws->parentNode?->removeChild($ws);
                    }
                }
            }
        }
    }

    private static function findMinHeadingLevel(DOMNode $node): ?int
    {
        $min = null;
        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if (preg_match('/^h([1-6])$/', strtolower($child->tagName), $m) === 1) {
                $level = (int) $m[1];
                $min = $min === null ? $level : min($min, $level);
            }
            $nested = self::findMinHeadingLevel($child);
            if ($nested !== null) {
                $min = $min === null ? $nested : min($min, $nested);
            }
        }

        return $min;
    }

    /**
     * @param  array<string, array{rendered: string, display: bool, raw: string}>  $mathSpans
     */
    private static function sanitizeChildren(
        DOMDocument $document,
        DOMNode $node,
        bool $community,
        int $headingShift,
        array $mathSpans,
        bool $insideCode = false,
        bool $insideHtmlCell = false,
    ): void {
        $allowedElements = $community
            ? array_values(array_diff(self::ALLOWED_ELEMENTS, ['img', 'div', 'span']))
            : self::ALLOWED_ELEMENTS;

        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMText) {
                if (! $insideCode && $insideHtmlCell && str_contains($child->nodeValue ?? '', '\\$')) {
                    $child->nodeValue = preg_replace_callback(
                        '/(\\\\*\\\\)\$/',
                        fn (array $m): string => str_repeat('\\', intdiv(strlen($m[1]), 2)).'$',
                        $child->nodeValue ?? ''
                    ) ?? $child->nodeValue;
                }
                if ($mathSpans !== []) {
                    self::replaceMathTokensInTextNode($document, $child, $mathSpans, $insideCode);
                }

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tagName = strtolower($child->tagName);

            if (in_array($tagName, self::BLOCKED_ELEMENTS, true) || ($community && $tagName === 'img')) {
                $child->parentNode?->removeChild($child);

                continue;
            }

            $childInsideCode = $insideCode || in_array($tagName, ['code', 'pre'], true);
            $childInsideHtmlCell = $insideHtmlCell || in_array($tagName, ['table', 'td', 'th', 'caption'], true);

            if (! in_array($tagName, $allowedElements, true)) {
                self::sanitizeChildren($document, $child, $community, $headingShift, $mathSpans, $childInsideCode, $childInsideHtmlCell);
                self::unwrapElement($child);

                continue;
            }

            if ($community && $headingShift > 0 && preg_match('/^h([1-6])$/', $tagName, $m) === 1) {
                $targetLevel = min(6, ((int) $m[1]) + $headingShift);
                $replacement = $document->createElement('h'.$targetLevel);
                while ($child->firstChild) {
                    $replacement->appendChild($child->firstChild);
                }
                $child->parentNode?->replaceChild($replacement, $child);
                $child = $replacement;
                $tagName = 'h'.$targetLevel;
            }

            self::sanitizeAttributes($child, $community, $mathSpans);
            self::sanitizeChildren($document, $child, $community, $headingShift, $mathSpans, $childInsideCode, $childInsideHtmlCell);
        }
    }

    /**
     * @param  array<string, array{rendered: string, display: bool, raw: string}>  $mathSpans
     */
    private static function replaceMathTokensInTextNode(
        DOMDocument $document,
        DOMText $textNode,
        array $mathSpans,
        bool $insideCode,
    ): void {
        $text = $textNode->nodeValue ?? '';
        if (! str_contains($text, 'mathspan') || ! $textNode->parentNode) {
            return;
        }

        $pattern = '/('.implode('|', array_map(fn (string $k) => preg_quote($k, '/'), array_keys($mathSpans))).')/';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (! is_array($parts) || count($parts) <= 1) {
            return;
        }

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (isset($mathSpans[$part])) {
                $spanData = $mathSpans[$part];

                if ($insideCode) {
                    $textNode->parentNode->insertBefore($document->createTextNode($spanData['raw']), $textNode);
                } else {
                    $span = $document->createElement('span');
                    $span->setAttribute('class', $spanData['display'] ? 'latex-pending latex-pending--display' : 'latex-pending');
                    $span->setAttribute('data-math-state', 'pending');
                    $span->appendChild($document->createTextNode($spanData['rendered']));
                    $textNode->parentNode->insertBefore($span, $textNode);
                }
            } else {
                $textNode->parentNode->insertBefore($document->createTextNode($part), $textNode);
            }
        }

        $textNode->parentNode->removeChild($textNode);
    }

    /**
     * @param  array<string, array{rendered: string, display: bool, raw: string}>  $mathSpans
     */
    private static function restoreMathText(string $value, array $mathSpans): string
    {
        foreach ($mathSpans as $token => $spanData) {
            $value = str_replace($token, $spanData['raw'], $value);
        }

        return $value;
    }

    private static function unwrapElement(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if (! $parent) {
            return;
        }

        while ($element->firstChild) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    /**
     * @param  array<string, array{rendered: string, display: bool, raw: string}>  $mathSpans
     */
    private static function sanitizeAttributes(DOMElement $element, bool $community, array $mathSpans): void
    {
        $tagName = strtolower($element->tagName);
        $allowed = $community
            ? match ($tagName) {
                'a' => ['href', 'target', 'rel'],
                'th' => ['colspan', 'rowspan', 'scope'],
                'td' => ['colspan', 'rowspan'],
                default => [],
            }
        : array_merge(
            self::GLOBAL_ATTRIBUTES,
            self::ATTRIBUTES_BY_ELEMENT[$tagName] ?? []
        );

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            $rawValue = $mathSpans !== []
                ? self::restoreMathText($attribute->value, $mathSpans)
                : $attribute->value;

            if ($rawValue !== $attribute->value) {
                $attribute->value = $rawValue;
            }

            $value = trim($rawValue);

            if (
                str_starts_with($name, 'on')
                || ! in_array($name, $allowed, true)
                || (in_array($name, self::URL_ATTRIBUTES, true) && ! self::isSafeUrl($value))
            ) {
                $element->removeAttributeNode($attribute);
            }
        }

        if ($community) {
            if ($tagName === 'a' && $element->hasAttribute('href')) {
                $href = trim($element->getAttribute('href'));
                if (preg_match('/^https?:\/\//i', $href) === 1) {
                    $element->setAttribute('target', '_blank');
                    $element->setAttribute('rel', 'nofollow noopener noreferrer');
                } else {
                    $element->removeAttribute('target');
                    $element->removeAttribute('rel');
                }
            }

            return;
        }

        if ($tagName === 'a' && $element->hasAttribute('target')) {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private static function isSafeUrl(string $url): bool
    {
        if (str_starts_with($url, '//')) {
            return false;
        }

        if ($url === '' || str_starts_with($url, '#') || str_starts_with($url, '/')) {
            return true;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return $scheme === null || in_array(strtolower($scheme), ['http', 'https', 'mailto'], true);
    }
}
