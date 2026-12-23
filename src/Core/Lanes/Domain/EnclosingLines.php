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

    // Set once a line was met that the other reading takes differently.
    private bool $readersDiffer = false;

    private function __construct(private readonly bool $quoteGoesOn)
    {
        $this->scopes = [MarkdownScope::page()];
    }

    /**
     * @param list<string>     $page
     * @param array<int, true> $moved
     *
     * @return list<int>
     */
    public static function of(array $page, array $moved, MatchingWork $work): array
    {
        $found = [];
        foreach (self::readingsOf($page, $work) as $at => $scan) {
            // Without the line itself, because a line that opens a list item is enclosed by what is above it and encloses only what follows.
            $enclosing = isset($moved[$at]) ? $scan->linesAbove($at) : [];
            $work->spend(count($enclosing));
            $found += array_fill_keys($enclosing, true);
        }

        return array_keys($found);
    }

    /**
     * @param list<string> $page
     *
     * @return list<int>
     */
    public static function linesWithoutLinks(array $page, MatchingWork $work): array
    {
        $found = [];
        foreach (self::readingsOf($page, $work) as $at => $scan) {
            if (!array_last($scan->scopes)->holdsLinks) {
                $found[$at] = true;
            }
        }

        return array_keys($found);
    }

    // The page as each kind of Markdown reader takes it, line by line, because what either of them finds counts.
    /**
     * @param list<string> $page
     *
     * @return iterable<int, self>
     */
    private static function readingsOf(array $page, MatchingWork $work): iterable
    {
        $first = new self(quoteGoesOn: true);
        yield from $first->through($page, $work);

        // Only for such a page, because on any other the second reading is the first one again.
        if ($first->readersDiffer) {
            yield from new self(quoteGoesOn: false)->through($page, $work);
        }
    }

    /**
     * @param list<string> $page
     *
     * @return iterable<int, self>
     */
    private function through(array $page, MatchingWork $work): iterable
    {
        foreach ($page as $at => $line) {
            if (!$this->readWithin($work, $line, $at)) {
                return;
            }

            yield $at => $this;
        }
    }

    // To the next multiple of four, as Markdown reads a tab, because an item's text is told by its column.
    private static function withTabsAsColumns(string $line): string
    {
        $parts = explode("\t", $line);
        $last = array_pop($parts);

        return implode('', array_map(static fn (string $part): string => $part.str_repeat(' ', 4 - strlen($part) % 4), $parts)).$last;
    }

    // One step for each level the line is read at; false once the allowance is overdrawn, because what is found by then is no whole answer and the caller drops it.
    private function readWithin(MatchingWork $work, string $line, int $at): bool
    {
        $work->spend(count($this->scopes));
        if ($work->isOverdrawn()) {
            return false;
        }

        $this->read(self::withTabsAsColumns(rtrim($line)), $at);

        return true;
    }

    private function read(string $line, int $at): void
    {
        [$depth, $rest] = $this->heldBy($line);
        $innermost = array_last($this->scopes);
        $staysInside = count($this->scopes) === $depth;
        if (($staysInside && $innermost->isVerbatim()) || (!$staysInside && ($innermost->goesOnWith($rest) || $this->goesOnWithAQuote($rest, $depth)))) {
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

    // Markdown readers differ on a line such as "2026. More" right under a quoted paragraph: it goes on with the quote, or it ends the quote and opens an item that encloses what follows. The next item of the list the line falls back to is that item for both.
    private function goesOnWithAQuote(string $line, int $depth): bool
    {
        if (!array_last($this->scopes)->holdsAnOpenParagraph() || !MarkdownScope::startsPastOne($line)) {
            return false;
        }

        $left = array_slice($this->scopes, $depth);
        if (!array_any($left, static fn (MarkdownScope $scope): bool => $scope->isQuote()) || true === array_first($left)?->isItemOfTheSameListAs($line)) {
            return false;
        }

        $this->readersDiffer = true;

        return $this->quoteGoesOn;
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
     * @return list<int>
     */
    private function linesAbove(int $at): array
    {
        return array_merge(...array_map(static fn (MarkdownScope $scope): array => $scope->linesAbove($at), $this->scopes));
    }
}
