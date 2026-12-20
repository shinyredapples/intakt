<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEndings;

// No round has ended, as with FixedRoundEndings, but each lookup is counted, because an unjudged-ending lookup per round is the cost a read of unrelated reviews must not pay (#5329).
final class CountedRoundEndings implements RoundEndings, RoundEndingLookup
{
    /** @var list<string> */
    private array $asked = [];

    public function lookup(): RoundEndingLookup
    {
        return $this;
    }

    public function ofUnjudged(string $roundId, int $reviewers, DateTimeImmutable $startedAt): ?RoundEnding
    {
        $this->asked[] = $roundId;

        return null;
    }

    /**
     * @return list<string>
     */
    public function roundsAsked(): array
    {
        return $this->asked;
    }
}
