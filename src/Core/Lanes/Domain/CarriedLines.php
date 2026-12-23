<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use Intakt\Plugin\Forge\Contract\BinaryFiles;

// The lines main added under docs/ after the branch left it, because a merge puts such a line on the old page and the branch carries it to the new one, where the pair would hide an edit as a move (docs/design/05-architecture/08-merge.md).
final readonly class CarriedLines
{
    // How BinaryFiles::escaped() starts every byte of a page that is not UTF-8.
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
        $showsEscapes = array_any(array_keys($held), static fn (string $key): bool => str_contains($key, self::ESCAPE));
        $keys = [];
        foreach (self::linesAddedBy($mainsPatch) as $line) {
            $isText = mb_check_encoding($line, 'UTF-8');
            // Only for a change that shows an escape, because escaping megabytes of images on main takes longer than the rest of the measure.
            if ($isText || $showsEscapes) {
                $key = self::keyOf($isText ? $line : new BinaryFiles()->escaped($line));
                $keys += isset($held[$key]) ? [$key => true] : [];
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

    // One at a time and no list of all, because the patch can have millions; a "+++" header read as a line of its own only counts more.
    /**
     * @return iterable<string>
     */
    private static function linesAddedBy(string $patch): iterable
    {
        for ($start = 0, $length = strlen($patch); $start < $length; $start = $end + 1) {
            $end = strpos($patch, "\n", $start);
            $end = false === $end ? $length : $end;
            if ('+' === $patch[$start] && $end > $start + 1) {
                yield substr($patch, $start + 1, $end - $start - 1);
            }
        }
    }

    // Without its link targets, because the move may have rewritten one in a line it carried.
    private static function keyOf(string $line): string
    {
        return MovedLineMatch::RewrittenLink->keyOf($line);
    }
}
