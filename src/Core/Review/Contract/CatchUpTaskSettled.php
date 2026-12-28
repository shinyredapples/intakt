<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

// Apart from CatchUpEnded, because the rejection is on record before its task is filed and a worker can die in between.
#[Exclude]
final readonly class CatchUpTaskSettled
{
    public function __construct(
        public string $round,
        public string $reviewer,
        // The run whose rejection it settles, because a run after a refused one can reject again.
        public string $run,
        // The issue's number; left out when the task was refused, because no issue exists then.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?int $task = null,
        // Set when no task may be filed for this rejection, because its run then counts as failed.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $refusal = null,
    ) {
    }

    public static function filed(CatchUpEnded $rejection, int $task): self
    {
        return new self($rejection->round, $rejection->reviewer, $rejection->run, $task);
    }

    public static function refused(CatchUpEnded $rejection, string $refusal): self
    {
        return new self($rejection->round, $rejection->reviewer, $rejection->run, refusal: $refusal);
    }

    // Asked of a stored row, because one without an outcome, or with two, would close a rejection nobody was ever pointed to.
    public function namesOneOutcome(): bool
    {
        return null === $this->refusal ? $this->task > 0 : null === $this->task && '' !== trim($this->refusal);
    }
}
