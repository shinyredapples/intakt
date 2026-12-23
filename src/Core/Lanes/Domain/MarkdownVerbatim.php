<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// A fenced block, or HTML whose content is no Markdown, because a "#" line in either is no heading.
final readonly class MarkdownVerbatim
{
    private const string FENCE = '/^ {0,3}(?:(`{3,})[^`]*|(~{3,}).*)$/s';
    // A closed list, because Markdown lets a tag of any other name start a block only alone on its line and outside a paragraph.
    private const string BLOCK_TAGS = 'address|article|aside|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|search|section|source|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul';
    private const string BLANK = '/^$/';
    private const array RAW = [
        '#^ {0,3}<(?:pre|script|style|textarea)(?:[ >]|$)#i' => '#</(?:pre|script|style|textarea)>#i',
        '/^ {0,3}<!--/' => '/-->/',
        '/^ {0,3}<\?/' => '/\?>/',
        '/^ {0,3}<![a-z]/i' => '/>/',
        '/^ {0,3}<!\[CDATA\[/' => '/\]\]>/',
        '#^ {0,3}</?(?:'.self::BLOCK_TAGS.')(?:[ >]|/>|$)#i' => self::BLANK,
    ];
    private const string LONE_TAG = '#^ {0,3}<(?:/[a-z][a-z0-9-]*+ *+|[a-z][a-z0-9-]*+(?: ++[a-z_:][a-z0-9:._-]*+(?: *+= *+(?:[^ "\'=<>`]++|\'[^\']*+\'|"[^"]*+"))?+)*+ *+/?)>$#i';

    private function __construct(
        // Null for HTML, because only the opening line of a fenced block counts as what encloses its lines.
        public ?int $fenceLine,
        private string $end,
    ) {
    }

    public static function openedBy(string $line, int $at): ?self
    {
        if (1 === preg_match(self::FENCE, $line, $marker)) {
            return new self($at, '' === $marker[1] ? $marker[2] : $marker[1]);
        }

        $raw = array_find_key(self::RAW, static fn (string $end, string $start): bool => 1 === preg_match($start, $line));

        return null === $raw ? null : new self(null, self::RAW[$raw]);
    }

    // Asked only outside a paragraph, because a lone tag of any other name goes on with the text above it.
    public static function openedByLoneTag(string $line): ?self
    {
        return 1 === preg_match(self::LONE_TAG, $line) ? new self(null, self::BLANK) : null;
    }

    // Also asked about HTML's own first line, because a comment may end where it starts.
    public function endsWith(string $line): bool
    {
        if (null === $this->fenceLine) {
            return 1 === preg_match($this->end, $line);
        }

        $text = ltrim($line, ' ');

        return strlen($line) - strlen($text) < 4 && strlen($text) >= strlen($this->end) && strspn($text, $this->end[0]) === strlen($text);
    }
}
