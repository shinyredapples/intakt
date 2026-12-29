<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A line's text inside the quotes and list items it stands in, outermost first, because each of them opens inside the other (https://spec.commonmark.org/0.31.2/#container-blocks).
#[Exclude]
final readonly class ContainedLine
{
    public const string BREAK = ' {0,3}([-*_])(?: *\1){2,} *$';
    private const string QUOTE = '/^ {0,3}> ?/';
    private const string LIST_ITEM = '/^( {0,3}(?:[-*+]|(\d{1,9})[.)]))(?:( +)(.*)|)$/s';
    private const int WIDEST_GAP = 4;
    private const int TAB_STOP = 4;

    // An item as the width its text is indented by and a quote as null, because only an item's depth differs.
    /**
     * @param list<?int> $containers
     */
    private function __construct(
        private array $containers,
        public string $text,
    ) {
    }

    public static function atTheStart(): self
    {
        return new self([], '');
    }

    // Only as deep as the line continues them, because a line without the marker or the indent ends a container and every one inside it.
    public function followedBy(string $line): self
    {
        $text = self::withSpacesForTabs($line);
        $continued = [];

        foreach ($this->containers as $container) {
            $inside = self::textInside($container, $text);

            if (null === $inside) {
                break;
            }

            $continued[] = $container;
            $text = $inside;
        }

        return new self($continued, $text);
    }

    public function withTextOf(self $other): self
    {
        return new self($this->containers, $other->text);
    }

    public function isInTheContainersOf(self $other): bool
    {
        return $this->containers === $other->containers;
    }

    public function isBlank(): bool
    {
        return '' === trim($this->text);
    }

    public function opened(MarkdownLine $before): ?self
    {
        return 1 === preg_match(self::QUOTE, $this->text, $quote)
            ? new self([...$this->containers, null], substr($this->text, strlen($quote[0])))
            : $this->openedItem($before);
    }

    // From the start of the line, because a tab reaches the next tab stop and not always four columns (https://spec.commonmark.org/0.31.2/#tabs).
    private static function withSpacesForTabs(string $line): string
    {
        $spaced = '';

        foreach (explode("\t", $line) as $index => $text) {
            $spaced .= (0 === $index ? '' : str_repeat(' ', self::TAB_STOP - strlen($spaced) % self::TAB_STOP)).$text;
        }

        return $spaced;
    }

    // Null when the line ends the container, because a blank line ends a quote but no item.
    private static function textInside(?int $container, string $text): ?string
    {
        if (null === $container) {
            return 1 === preg_match(self::QUOTE, $text, $quote) ? substr($text, strlen($quote[0])) : null;
        }

        if ('' === trim($text)) {
            return '';
        }

        return strspn($text, ' ') >= $container ? substr($text, $container) : null;
    }

    private function openedItem(MarkdownLine $before): ?self
    {
        $startsAnItem = 1 === preg_match(self::LIST_ITEM, $this->text, $item) && 1 !== preg_match('/^'.self::BREAK.'/', $this->text);
        [, $marker, $number, $gap, $text] = array_pad($item, 5, '');
        // Only an item with text, numbered 1 when ordered, interrupts a paragraph (https://spec.commonmark.org/0.31.2/#list-items).
        $isParagraphText = MarkdownLine::Paragraph === $before && ('' === $text || 1 !== (int) ('' === $number ? 1 : $number));

        return $startsAnItem && !$isParagraphText ? $this->insideAnItem($marker, '' === $text ? '' : $gap) : null;
    }

    // One column after the marker when the gap is wider, because the rest is indented code in the item (https://spec.commonmark.org/0.31.2/#list-items).
    private function insideAnItem(string $marker, string $gap): self
    {
        $width = strlen($marker) + (in_array(strlen($gap), range(1, self::WIDEST_GAP), true) ? strlen($gap) : 1);

        return new self([...$this->containers, $width], substr($this->text, $width));
    }
}
