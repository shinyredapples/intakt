<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;

final readonly class StoredVerdicts
{
    public function __construct(
        #[Target('stored')]
        private SerializerInterface $serializer,
    ) {
    }

    /**
     * @param array<string, ApprovalProof> $proofs
     *
     * @return list<PanelVerdict>
     */
    // The proofs come by reviewer id from the ledger, because a stored verdict holds the reviewer's answer and no proof.
    public function of(ReviewRound $round, array $proofs = []): array
    {
        $verdicts = [];

        foreach ($round->reviewers() as $reviewer) {
            $verdict = $this->ofReviewer($reviewer);

            if ($verdict instanceof Verdict) {
                $verdicts[] = new PanelVerdict($reviewer->tier(), $verdict, ReviewLane::ofRole($reviewer->roleName()), $proofs[$reviewer->id()->toRfc4122()] ?? null);
            }
        }

        return $verdicts;
    }

    public function ofReviewer(RoundReviewer $reviewer): ?Verdict
    {
        $json = $reviewer->verdictJson();

        // Read as the reviewer's answer format, because a stored round holds the JSON that format defines.
        return null === $json ? null : $this->serializer->deserialize($json, ReviewerAnswer::class, JsonEncoder::FORMAT)->toVerdict();
    }

    // Blocked and failed are named apart, so the line says what the dashboard's chip says for the same reviewer; one home, because the review command and the loop's publication must name a reviewer's blockage alike.
    public function reasonOf(RoundReviewer $reviewer): ?string
    {
        $failure = $reviewer->failure();

        if (null !== $failure) {
            return $reviewer->roleName().' reviewer '.(ReviewerState::Blocked === $reviewer->state() ? 'blocked, ' : 'failed, ').new FailureInWords()->of($failure);
        }

        $blocked = $this->ofReviewer($reviewer)?->blockedReason();

        return null === $blocked ? null : $reviewer->roleName().' reviewer blocked, '.$blocked;
    }
}
