<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

#[Exclude]
final readonly class CatchUpEnded
{
    /**
     * @param list<Finding>      $findings
     * @param list<FollowUpNote> $followUps
     */
    public function __construct(
        // The due row of this round and reviewer holds the change, the landing and the role, so they are named here and not copied.
        public string $round,
        public string $reviewer,
        // Each run has its own, because another run of the same catch-up is another attempt.
        public string $run,
        // Left out when the run gave no verdict, so a failed catch-up never reads as one.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?Decision $decision,
        // Whole, because the change has landed and no round, checkout or act list keeps what this reviewer found.
        public array $findings = [],
        public array $followUps = [],
        // Set for a run without a verdict and for a blocked one, because the decision alone does not say what stopped the review.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $reason = null,
        // The key of the account the run went to last, because a retry must run on another one; left out when no call was sent and no review job gave a result, and in rows written before a retry existed.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $account = null,
    ) {
    }

    // A review that judged nothing, so neither an approval nor a rejection; without a get, is or has in the name, because the serializer would store it.
    public function failed(): bool
    {
        return !$this->decision instanceof Decision || Decision::Blocked === $this->decision;
    }

    public function onAccount(?string $account): self
    {
        return clone($this, ['account' => $account]);
    }

    public static function withVerdict(CatchUpDue $due, string $run, Verdict $verdict): self
    {
        return new self($due->round, $due->reviewer, $run, $verdict->verdict, $verdict->findings, $verdict->follow_ups, $verdict->blockedReason());
    }

    public static function withoutVerdict(CatchUpDue $due, string $run, string $reason): self
    {
        return new self($due->round, $due->reviewer, $run, null, reason: $reason);
    }
}
