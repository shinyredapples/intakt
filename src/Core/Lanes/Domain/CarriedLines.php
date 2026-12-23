<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\BinaryFiles;

// The lines main added under docs/ after the branch left it, because a merge puts such a line on the old page and the branch carries it to the new one, where the pair would hide an edit as a move (docs/design/05-architecture/08-merge.md).
final readonly class CarriedLines
{
    // The start of every escape BinaryFiles::escaped() writes, because the change shows a page that is not UTF-8 with them.
    private const string ESCAPE = "\u{FFFD}{";

    /**
     * @param array<string, true> $keys
     */
    private function __construct(private array $keys)
    {
    }

    // Only those the change holds too, because main's patch can be many times as large as the change.
    /**
     * @param list<PatchedFile> $files
     */
    public static function heldBy(array $files, string $mainsPatch): self
    {
        if ('' === $mainsPatch) {
            return new self([]);
        }

        $held = self::keysOf($files);
        // Only for a change that shows an escape, because escaping megabytes of images on main takes longer than the rest of the measure.
        $escapes = array_any(array_keys($held), static fn (string $key): bool => str_contains($key, self::ESCAPE));
        $keys = [];
        $added = self::linesAddedBy($mainsPatch);
        foreach ($escapes ? self::alsoEscaped($added) : $added as $line) {
            $key = self::keyOf($line);
            if (isset($held[$key])) {
                $keys[$key] = true;
            }
        }

        return new self($keys);
    }

    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public function leftOutOf(array $lines): array
    {
        return [] === $this->keys ? $lines : array_values(array_filter($lines, fn (string $line): bool => !isset($this->keys[self::keyOf($line)])));
    }

    /**
     * @param list<PatchedFile> $files
     *
     * @return array<string, true>
     */
    private static function keysOf(array $files): array
    {
        $keys = [];
        foreach (array_filter($files, static fn (PatchedFile $file): bool => $file->canHoldMovedText()) as $file) {
            foreach ($file->blocks as $block) {
                foreach ([...$block->removed, ...$block->added] as $line) {
                    $keys[self::keyOf($line)] = true;
                }
            }
        }

        return $keys;
    }

    // One at a time and no list of all, because the patch can have millions. Only inside a hunk, where "+++ b" is an added line; outside it names a file.
    /**
     * @return iterable<string>
     */
    private static function linesAddedBy(string $patch): iterable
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
            if ($inHunk && '+' === $patch[$start] && $end > $start + 1) {
                yield substr($patch, $start + 1, $end - $start - 1);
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

    // Without its link targets, because the move may have rewritten one in a line it carried.
    private static function keyOf(string $line): string
    {
        return MovedLineMatch::RewrittenLink->keyOf($line);
    }
}
