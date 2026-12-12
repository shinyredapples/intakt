<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Review\Contract\PromptCut;

// The whole description stays in the task, so the reviewer prompt's own cut announces the rest outside the fence and refuses an approval; only its order changes when the task passes the ceiling, because that cut keeps the head and would otherwise drop the configured instruction.
final readonly class WatchedTaskText
{
    private const string GAP = "\n\n";

    // trim() knows only ASCII whitespace, so a description of non-breaking or ideographic spaces would count as text; a description that is not valid UTF-8 fails the match and is kept.
    private const string ONLY_WHITESPACE = '/\A[\s\p{Z}\x{85}]*\z/u';

    public function __construct(private string $instruction)
    {
    }

    public function of(string $title, string $description): string
    {
        if (1 === preg_match(self::ONLY_WHITESPACE, $description)) {
            return $title.self::GAP.$this->instruction;
        }

        $whole = implode(self::GAP, [$title, $description, $this->instruction]);

        return strlen($whole) <= PromptCut::CEILING_BYTES ? $whole : $this->withTheInstructionInsideTheCeiling($title, $description);
    }

    // The part of the description that fits goes before the instruction and the rest after it, so the prompt cut drops only description text; with no room, the instruction directly follows the title, as without a description.
    private function withTheInstructionInsideTheCeiling(string $title, string $description): string
    {
        $room = PromptCut::CEILING_BYTES - strlen($title.self::GAP.self::GAP.$this->instruction);
        $shown = mb_strcut($description, 0, max(0, $room), 'UTF-8');

        return implode(self::GAP, array_filter([$title, $shown, $this->instruction, substr($description, strlen($shown))], static fn (string $part): bool => '' !== $part));
    }
}
