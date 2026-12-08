<?php

declare(strict_types=1);

namespace Intakt\Gates;

final readonly class MarkdownContainers
{
    // Because a line goes on in a quote only after its ">" and in an item only at its content column, each quote (null) or item content column a line opens is matched again on the lines after it, outermost first.
    /**
     * @param list<int|null> $open
     *
     * @return array{list<int|null>, string}
     */
    public function entered(string $text, array $open): array
    {
        [$kept, $text] = $this->kept($text, $open);

        return $this->opened($text, $kept);
    }

    /**
     * @param list<int|null> $open
     *
     * @return array{list<int|null>, string}
     */
    public function kept(string $text, array $open): array
    {
        $kept = [];

        foreach ($open as $container) {
            $inside = $this->inside($text, $container);

            if (null === $inside) {
                break;
            }

            $kept[] = $container;
            $text = $inside;
        }

        return [$kept, $text];
    }

    private function inside(string $text, ?int $container): ?string
    {
        $indents = new MarkdownListIndents();

        if (null === $container) {
            return 1 === preg_match(MarkdownPage::QUOTE_MARKER, $text, $marker) ? substr($text, strlen($marker[0])) : null;
        }

        return '' === trim($text) || $indents->indent($text) >= $container ? $indents->outdented($text, $container) : null;
    }

    /**
     * @param list<int|null> $open
     *
     * @return array{list<int|null>, string}
     */
    private function opened(string $text, array $open): array
    {
        $indents = new MarkdownListIndents();

        if (1 === preg_match(MarkdownPage::QUOTE_MARKER, $text, $marker)) {
            return $this->opened(substr($text, strlen($marker[0])), [...$open, null]);
        }

        if ($indents->startsANestedItem((string) preg_replace('/^ {0,3}/', '', $text))) {
            return $this->opened($indents->afterMarker($text), [...$open, $indents->contentIndent($text)]);
        }

        return [$open, $text];
    }
}
