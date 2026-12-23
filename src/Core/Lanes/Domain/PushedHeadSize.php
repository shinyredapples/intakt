<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

// Plain code, because no model may decide a size (docs/design/05-architecture/07-reviews.md): code by its changed lines, prose by its word diff, in characters and summed once, after the move check.
final readonly class PushedHeadSize
{
    // Twenty times the default limit in bytes, and few enough lines that even a patch where every second one changed fits the worker's 512 MB, because running out of memory ends the tick and hands nothing over.
    private const int LONGEST_READ = 4_000_000;
    private const int MOST_LINES_READ = 250_000;

    // No number for a change too large to read, because nothing measured it.
    public function __construct(public ?int $characters)
    {
    }

    public static function tooLargeToRead(): self
    {
        return new self(null);
    }

    // The whole change, because the contract measures the pull request and never the latest push alone; with what main changed under docs/ since the branch left it, because a line carried from there is no move.
    public static function ofPatch(string $patch, string $mainsDocsPatch = ''): self
    {
        // Its own length, because no changed text is missing from it, so a patch too long to measure is handed over instead of measured.
        if (strlen($patch) > self::LONGEST_READ || substr_count($patch, "\n") > self::MOST_LINES_READ) {
            return new self(strlen($patch));
        }

        $characters = 0;
        $work = new MatchingWork();
        $files = PatchReader::read($patch);
        foreach (MovedLines::leftOut($files, CarriedLines::heldBy($files, $mainsDocsPatch), new MatchingWork()) as $file) {
            $characters += WordDiffSize::of([], $file->enclosing, $work);
            foreach ($file->blocks as $block) {
                $characters += $file->isProse() ? WordDiffSize::of($block->removed, $block->added, $work) : self::lengthOf([...$block->removed, ...$block->added]);
            }
        }

        return new self($characters);
    }

    // Strictly above, because a head at the limit still fits the size contract. Past any limit without a number, because a review could not read that change either.
    public function isPast(int $limit): bool
    {
        return null === $this->characters || $this->characters > $limit;
    }

    /**
     * @param array<int, string> $lines
     */
    private static function lengthOf(array $lines): int
    {
        return array_sum(array_map(mb_strlen(...), $lines));
    }
}
