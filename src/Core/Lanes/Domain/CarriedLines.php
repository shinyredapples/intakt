<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\BinaryFiles;

// The lines main added under docs/ after the branch left it, because a merge puts such a line on the old page and the branch carries it to the new one, where the pair would hide an edit as a move (docs/design/05-architecture/08-merge.md).
final readonly class CarriedLines
{
    // By the line's own text, because the search for links is slow and each pass of the matching asks for every line again.
    /**
     * @param array<string, string> $lines
     */
    private function __construct(private array $lines)
    {
    }

    // Only those the change holds too, because main's patch can be many times as large as the change.
    /**
     * @param list<PatchedFile> $files
     */
    public static function heldBy(array $files, string $mainsPatch): self
    {
        $changed = '' === $mainsPatch ? [] : self::changedIn($files);
        if ([] === $changed) {
            return new self([]);
        }

        $added = self::linesAddedBy($mainsPatch, self::longestWithAPartnerIn($changed));
        // Only for a change that shows an escape, because escaping megabytes of images on main takes longer than the rest of the measure.
        $added = array_any($changed, new BinaryFiles()->holdsAnEscape(...)) ? self::alsoEscaped($added) : $added;
        $held = array_fill_keys($changed, true);
        $carried = [];
        foreach ($added as $line) {
            $key = MovedLineMatch::RewrittenLink->keyOf($line);
            if (isset($held[$key])) {
                $carried[$key] = true;
            }
        }

        return new self(array_filter($changed, static fn (string $key): bool => isset($carried[$key])));
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public function leftOutOf(array $lines): array
    {
        return [] === $this->lines ? $lines : array_values(array_filter($lines, fn (string $line): bool => !isset($this->lines[MovedLineMatch::Identical->keyOf($line)])));
    }

    // Each line's text with its key without link targets, because the move may have rewritten one in a line it carried.
    /**
     * @param list<PatchedFile> $files
     *
     * @return array<string, string>
     */
    private static function changedIn(array $files): array
    {
        $keys = [];
        foreach (array_filter($files, static fn (PatchedFile $file): bool => $file->canHoldMovedText()) as $file) {
            foreach ($file->blocks as $block) {
                foreach ([...$block->removed, ...$block->added] as $line) {
                    $keys[MovedLineMatch::Identical->keyOf($line)] ??= MovedLineMatch::RewrittenLink->keyOf($line);
                }
            }
        }

        return $keys;
    }

    // In bytes, because a line too long to be searched for links matches only as it is, and an escape makes it no shorter.
    /**
     * @param non-empty-array<string, string> $changed
     */
    private static function longestWithAPartnerIn(array $changed): int
    {
        return max(MovedLineMatch::LONGEST_LINE_WITH_LINKS, max(array_map(strlen(...), $changed)));
    }

    // One at a time and no list of all, because the patch can have millions, and none over the longest, because a copy of one with its escapes could take the worker's memory. Only inside a hunk, where "+++ b" is an added line; outside it names a file.
    /**
     * @return iterable<string>
     */
    private static function linesAddedBy(string $patch, int $longest): iterable
    {
        $inHunk = false;
        for ($start = 0, $length = strlen($patch); $start < $length; $start = $end + 1) {
            $end = strpos($patch, "\n", $start);
            $end = false === $end ? $length : $end;
            // The first byte is enough, because no line of a hunk starts with "@" or "d", only a hunk's header and the next file's "diff --git".
            $inHunk = match ($patch[$start]) {
                '@' => true,
                'd' => false,
                default => $inHunk,
            };
            $bytes = $end - $start - 1;
            if ($inHunk && '+' === $patch[$start] && $bytes > 0 && $bytes <= $longest) {
                yield substr($patch, $start + 1, $bytes);
            }
        }
    }

    // Both forms, because a page that is text shows a line as it is, also beside one that shows it escaped.
    /**
     * @param iterable<string> $lines
     *
     * @return iterable<string>
     */
    private static function alsoEscaped(iterable $lines): iterable
    {
        $binaries = new BinaryFiles();
        foreach ($lines as $line) {
            yield $line;
            yield $binaries->escapedInAFileThatIsNotText($line);
        }
    }
}
