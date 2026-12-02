<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

// One home for the names the team renamed (#4032, docs/guide/glossary.md), so every dashboard text test refuses the same ones; a text may still name one inside "(formerly ...)".
trait RemovedTeamNames
{
    private static function assertNamesNoRemovedTeamName(string $text): void
    {
        $withoutFormerly = (string) preg_replace('/\(formerly [^)]*\)/i', '', $text);

        self::assertDoesNotMatchRegularExpression('/\b(judges?|judged|judging|builders?|planners?|attackers?|gatekeepers?|sizers?|triage|panel|maintainer agent)\b/i', $withoutFormerly, $text);
    }

    // The parts of a page are checked one by one, so a "(formerly" in one part cannot cover a name in the next.
    /** @param list<string> $texts */
    private static function assertNoPartNamesARemovedTeamName(array $texts): void
    {
        foreach ($texts as $text) {
            self::assertNamesNoRemovedTeamName($text);
        }
    }
}
