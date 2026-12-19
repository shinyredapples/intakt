<?php

declare(strict_types=1);

namespace Intakt\Tests\JourneyPage;

// Pages lets a browser keep a stylesheet or script for ten minutes, so a published page names each one by its content's hash: an old copy would style a new page.
final readonly class PageLinks
{
    private const string ATTRIBUTE = '/(?<=[\s"\'])(?<name>[^\s=\/>"\']+)(?<equals>\s*=\s*)(?:(?<quote>["\'])(?<value>.*?)\k<quote>|(?<bare>[^\s"\'=<>`]+))/is';
    // A tag's quoted values are read whole, so a > or a tag written inside one ends nothing. Every quantifier is possessive and text is taken in runs, so a long page costs no PCRE stack.
    private const string VALUES = '(?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+';
    // In HTML, comments, elements whose content is text (opening tag, then up to its closing tag or the page's end; HTML ignores a slash before the > of these, so <title/> opens text too) and every other tag are skipped whole, so only real link and script tags are rewritten. <svg> and <math> open foreign content.
    private const string HTML = '/\G(?:<!--.*?-->|<(?<text>style|textarea|title|xmp|noembed|noframes|iframe)(?=[\s>\/])'.self::VALUES.'>(?:.*?<\/\k<text>\s*+>|.*+)|<link(?<lattr>(?=[\s\/>])'.self::VALUES.')>|<script(?<sattr>(?=[\s\/>])'.self::VALUES.')>(?<body>.*?<\/script\s*+>|.*+)|<(?<foreign>svg|math)(?=[\s\/>])(?<fattr>'.self::VALUES.')>|<\/?[a-z][^\s\/>"\']*+'.self::VALUES.'>|[^<]++|<)/is';
    // In SVG and MathML, a CDATA section holds text up to ]]>, its elements are not HTML's, so nothing is rewritten (a self-closing <title/> is a plain tag), and the foreign content ends with the closing tag of its outermost <svg> or <math>.
    private const string FOREIGN = '/\G(?:<!--.*?-->|<!\[CDATA\[.*?(?:\]\]>|\z)|<(?<foreign>svg|math)(?=[\s\/>])(?<fattr>'.self::VALUES.')>|<\/(?<close>svg|math)(?=[\s\/>])'.self::VALUES.'>|<\/?[a-z][^\s\/>"\']*+'.self::VALUES.'>|[^<]++|<)/is';

    /**
     * @param array<string, string> $files
     */
    public function __construct(private array $files)
    {
    }

    /**
     * @throws PageLinksFailed
     */
    public function versioned(string $content): string
    {
        $published = '';
        $depth = 0;
        $at = 0;

        while ($at < strlen($content)) {
            $match = $this->tokenAt($content, $at, $depth);
            $at += strlen($match[0] ?? '');
            $depth += $this->depthChange($match);
            $published .= $this->published($match);
        }

        return $published;
    }

    /**
     * @return array<int|string, string|null>
     */
    private function tokenAt(string $content, int $at, int $depth): array
    {
        if (1 !== preg_match(0 === $depth ? self::HTML : self::FOREIGN, $content, $match, PREG_UNMATCHED_AS_NULL, $at)) {
            throw new PageLinksFailed(preg_last_error_msg());
        }

        return $match;
    }

    /**
     * @param array<int|string, string|null> $match
     */
    private function depthChange(array $match): int
    {
        if (null !== ($match['foreign'] ?? null) && !str_ends_with($match['fattr'] ?? '', '/')) {
            return 1;
        }

        return null !== ($match['close'] ?? null) ? -1 : 0;
    }

    /**
     * @param array<int|string, string|null> $match
     */
    private function published(array $match): string
    {
        $token = $match[0] ?? '';
        $script = $match['sattr'] ?? null;
        $link = $match['lattr'] ?? '';

        if (null !== $script) {
            return substr($token, 0, 7).$this->versionAttribute($script, 'src').'>'.($match['body'] ?? '');
        }

        return '' !== $link && $this->isStylesheet($link) ? substr($token, 0, 5).$this->versionAttribute($link, 'href').'>' : $token;
    }

    private function versionAttribute(string $attributes, string $name): string
    {
        return preg_replace_callback(self::ATTRIBUTE, fn (array $one): string => $this->rewritten($one, $name), $attributes, flags: PREG_UNMATCHED_AS_NULL)
            ?? throw new PageLinksFailed(preg_last_error_msg());
    }

    /**
     * @param array<int|string, string|null> $one
     */
    private function rewritten(array $one, string $name): string
    {
        $quote = $one['quote'] ?? null;

        if (null === $quote || strtolower($one['name'] ?? '') !== $name) {
            return $one[0] ?? '';
        }

        return ($one['name'] ?? '').($one['equals'] ?? '').$quote.$this->versionLink($one['value'] ?? '').$quote;
    }

    // Only a quoted value that is exactly assets/<copied file> changes, because a query, a fragment or a bare value is not ours to rewrite.
    private function versionLink(string $link): string
    {
        return isset($this->files[$link]) && str_starts_with($link, 'assets/') && !str_contains($link, '?') && !str_contains($link, '#')
            ? $link.'?v='.substr(hash('sha256', $this->files[$link]), 0, 8)
            : $link;
    }

    private function isStylesheet(string $attributes): bool
    {
        return array_any($this->attributes($attributes), $this->isStylesheetRel(...));
    }

    /**
     * @return array<int, array<int|string, string|null>>
     */
    private function attributes(string $attributes): array
    {
        if (false === preg_match_all(self::ATTRIBUTE, $attributes, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            throw new PageLinksFailed(preg_last_error_msg());
        }

        return $found;
    }

    /**
     * @param array<int|string, string|null> $one
     */
    private function isStylesheetRel(array $one): bool
    {
        if ('rel' !== strtolower($one['name'] ?? '')) {
            return false;
        }

        $words = preg_split('/\s+/', strtolower($one['value'] ?? $one['bare'] ?? ''));

        if (false === $words) {
            throw new PageLinksFailed(preg_last_error_msg());
        }

        return in_array('stylesheet', $words, true);
    }
}
