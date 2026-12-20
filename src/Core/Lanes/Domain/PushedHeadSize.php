<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Plain code with no model call (docs/design/05-architecture/07-reviews.md#an-oversized-head-goes-to-the-maintainer-not-to-the-reviewers): code by its changed lines, prose by its word diff, both in characters and summed once, after the move check.
final readonly class PushedHeadSize
{
    public function __construct(public int $characters)
    {
    }

    // The whole change, the merge base to the head, never the latest push alone.
    public static function ofPatch(string $patch): self
    {
        $characters = 0;
        foreach (MovedLines::leftOut(PatchReader::read($patch)) as $file) {
            foreach ($file->blocks as $block) {
                $characters += $file->isProse() ? WordDiffSize::of($block->removed, $block->added) : self::lengthOf([...$block->removed, ...$block->added]);
            }
        }

        return new self($characters);
    }

    // At the limit still fits, one character above it does not.
    public function isPast(int $limit): bool
    {
        return $this->characters > $limit;
    }

    /**
     * @param list<string> $lines
     */
    private static function lengthOf(array $lines): int
    {
        return array_sum(array_map(mb_strlen(...), $lines));
    }
}
