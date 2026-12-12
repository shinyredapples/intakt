<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Review\Contract\PromptCut;

// The description is cut here, before the reviewer prompt's own cut, because that cut keeps the head of the whole task and a long description would push the configured instruction after it out of the prompt.
final readonly class WatchedTaskText
{
    public const string CUT_NOTE = 'Intakt cut the pull request description above: %d of %d bytes are shown and the rest is left out.';

    private const string GAP = "\n\n";

    public function __construct(private string $instruction)
    {
    }

    public function of(string $title, string $description): string
    {
        if ('' === trim($description)) {
            return $title.self::GAP.$this->instruction;
        }

        $room = PromptCut::CEILING_BYTES - strlen($title.self::GAP.self::GAP.$this->instruction);

        return strlen($description) <= $room
            ? implode(self::GAP, [$title, $description, $this->instruction])
            : $this->withCut($title, $description, $room);
    }

    // The notice is measured at its longest, with the whole size in both places, so the shown part can never push the task past the ceiling.
    private function withCut(string $title, string $description, int $room): string
    {
        $all = strlen($description);
        $shown = mb_strcut($description, 0, max(0, $room - strlen(self::GAP.sprintf(self::CUT_NOTE, $all, $all))), 'UTF-8');
        $notice = sprintf(self::CUT_NOTE, strlen($shown), $all);

        return implode(self::GAP, array_filter([$title, $shown, $notice, $this->instruction], static fn (string $part): bool => '' !== $part));
    }
}
