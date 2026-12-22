<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The heading path and every list item, block quote, table header and fence above a moved line, because the same text under another heading or item can mean something else (docs/design/05-architecture/07-reviews.md).
#[Exclude]
final class EnclosingLines
{
    // Far deeper than any page nests, because every level costs a pass over the line and a line of a million ">" must not hold a tick up.
    private const int DEEPEST = 100;

    /** @var non-empty-list<MarkdownScope> */
    private array $scopes;

    private function __construct()
    {
        $this->scopes = [MarkdownScope::page()];
    }

    /**
     * @param list<string>     $page
     * @param array<int, true> $moved
     *
     * @return list<int>
     */
    public static function of(array $page, array $moved): array
    {
        $scan = new self();
        $found = [];
        foreach ($page as $at => $line) {
            $scan->read(self::withTabsAsColumns(rtrim($line)), $at);
            // Without the line itself, because a line that opens a list item is enclosed by what is above it and encloses only what follows.
            $found += isset($moved[$at]) ? array_diff_key($scan->open(), [$at => true]) : [];
        }

        return array_keys($found);
    }

    /**
     * @param list<string> $page
     *
     * @return list<int>
     */
    public static function linesWithoutLinks(array $page): array
    {
        $scan = new self();
        $found = [];
        foreach ($page as $at => $line) {
            $scan->read(self::withTabsAsColumns(rtrim($line)), $at);
            if (!array_last($scan->scopes)->holdsLinks) {
                $found[] = $at;
            }
        }

        return $found;
    }

    // To the next multiple of four, as Markdown reads a tab, because an item's text is told by its column.
    private static function withTabsAsColumns(string $line): string
    {
        $parts = explode("\t", $line);
        $last = array_pop($parts);

        return implode('', array_map(static fn (string $part): string => $part.str_repeat(' ', 4 - strlen($part) % 4), $parts)).$last;
    }

    private function read(string $line, int $at): void
    {
        [$depth, $rest] = $this->heldBy($line);
        $innermost = array_last($this->scopes);
        $staysInside = count($this->scopes) === $depth;
        if (($staysInside && $innermost->isVerbatim()) || (!$staysInside && $innermost->goesOnWith($rest))) {
            $innermost->read($rest, $at);

            return;
        }

        $this->scopes = [$this->scopes[0], ...array_slice($this->scopes, 1, $depth - 1)];
        $rest = $this->openedIn($rest, $at);
        array_last($this->scopes)->read($rest, $at);
    }

    /**
     * @return array{int, string}
     */
    private function heldBy(string $line): array
    {
        $depth = 1;
        foreach (array_slice($this->scopes, 1) as $scope) {
            $inside = $scope->within($line);
            if (null === $inside) {
                break;
            }

            $line = $inside;
            ++$depth;
        }

        return [$depth, $line];
    }

    private function openedIn(string $line, int $at): string
    {
        while (count($this->scopes) < self::DEEPEST && array_last($this->scopes)->letsOpen($line)) {
            $opened = MarkdownScope::openedBy($line, $at);
            if (null === $opened) {
                break;
            }

            array_last($this->scopes)->endParagraph();
            [$this->scopes[], $line] = $opened;
        }

        return $line;
    }

    /**
     * @return array<int, true>
     */
    private function open(): array
    {
        return array_fill_keys(array_merge(...array_map(static fn (MarkdownScope $scope): array => $scope->lines(), $this->scopes)), true);
    }
}
