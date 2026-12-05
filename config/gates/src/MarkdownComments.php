<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownComments
{
    // Because in CommonMark a "<!--" left open hides the lines up to the one holding "-->", whether it starts an HTML block or sits inline after prose or a list marker.
    private const string START = '<!--';

    private const string CLOSED_COMMENT = '/<!--.*?-->/';

    private const string END = '-->';

    /** @var array<int, string> */
    private array $visible;

    /** @var array<int, true> */
    private array $hidden;

    /**
     * @param list<string>                 $contents
     * @param array<int, MarkdownLineKind> $kinds
     * @param list<int>                    $depths
     */
    public function __construct(array $contents, array $kinds, array $depths)
    {
        $visible = [];
        $hidden = [];
        $open = false;
        $inline = false;
        $depth = 0;

        foreach ($contents as $index => $text) {
            // An HTML block inside a quote takes no lazy continuation, so it ends where the quote ends; an inline comment stays in its paragraph.
            if ($open && ($inline || $depths[$index] >= $depth)) {
                $hidden[$index] = true;
                $text = $this->afterEnd($text);
            } else {
                $inline = false;
                $text = MarkdownLineKind::Code === $kinds[$index] ? '' : $text;
            }

            if (null === $text) {
                $visible[$index] = '';

                continue;
            }

            // The rest after "-->" is read like any line outside a comment, so a second comment opened on the closing line is tracked too.
            $text = $this->withoutClosed($text);
            $before = $this->beforeStart($text);
            $inline = $inline || '' !== trim($this->withoutMarker($before, $kinds[$index]));
            $open = $before !== $text && (!$inline || $this->endsInParagraph($contents, $index));
            $visible[$index] = $open ? $before : $text;
            $depth = $depths[$index];
        }

        $this->visible = $visible;
        $this->hidden = $hidden;
    }

    public function visible(int $index): string
    {
        return $this->visible[$index] ?? '';
    }

    public function hides(int $index): bool
    {
        return isset($this->hidden[$index]);
    }

    private function afterEnd(string $text): ?string
    {
        $end = strpos($text, self::END);

        return false === $end ? null : substr($text, $end + strlen(self::END));
    }

    private function withoutClosed(string $text): string
    {
        return preg_replace(self::CLOSED_COMMENT, '', $text) ?? $text;
    }

    private function beforeStart(string $text): string
    {
        $start = strpos($text, self::START);

        return false === $start ? $text : substr($text, 0, $start);
    }

    // Because a "<!--" right after a list marker starts an HTML block in the item, the marker is no text before it.
    private function withoutMarker(string $before, MarkdownLineKind $kind): string
    {
        return MarkdownLineKind::ListItem === $kind ? (preg_replace(MarkdownLineKinds::LIST_ITEM, '', $before) ?? $before) : $before;
    }

    /**
     * Because an inline comment cannot cross a paragraph break, a "<!--" after text with a blank line before any "-->" is plain text and hides nothing.
     *
     * @param list<string> $contents
     */
    private function endsInParagraph(array $contents, int $opener): bool
    {
        foreach (array_slice($contents, $opener + 1) as $text) {
            if ('' === trim($text)) {
                return false;
            }

            if (str_contains($text, self::END)) {
                return true;
            }
        }

        return false;
    }
}
