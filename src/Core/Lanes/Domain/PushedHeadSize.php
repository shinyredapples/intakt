<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Plain code, because no model may decide a size (docs/design/05-architecture/07-reviews.md): code by its changed lines, prose by its word diff, in characters and summed once, after the move check.
final readonly class PushedHeadSize
{
    // In bytes; twenty times the default limit, and few enough that even a patch of one-character lines, split into several arrays at once, fits the worker's memory, because running out of it ends the tick and hands nothing over.
    private const int LONGEST_READ = 4_000_000;

    public function __construct(public int $characters)
    {
    }

    // The whole change, because the contract measures the pull request and never the latest push alone.
    public static function ofPatch(string $patch): self
    {
        // Its own length, because that is never less than what its lines measure, so a patch too long to read is handed over instead of read.
        if (strlen($patch) > self::LONGEST_READ) {
            return new self(strlen($patch));
        }

        $characters = 0;
        $work = new MatchingWork();
        foreach (MovedLines::leftOut(PatchReader::read($patch), new MatchingWork()) as $file) {
            $characters += WordDiffSize::of([], $file->enclosing, $work);
            foreach ($file->blocks as $block) {
                $characters += $file->isProse() ? WordDiffSize::of($block->removed, $block->added, $work) : self::lengthOf([...$block->removed, ...$block->added]);
            }
        }

        return new self($characters);
    }

    // Strictly above, because a head at the limit still fits the size contract.
    public function isPast(int $limit): bool
    {
        return $this->characters > $limit;
    }

    /**
     * @param array<int, string> $lines
     */
    private static function lengthOf(array $lines): int
    {
        return array_sum(array_map(mb_strlen(...), $lines));
    }
}
