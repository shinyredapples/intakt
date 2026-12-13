<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use DomainException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;

// Thrown instead of returning the refusal on a first try, so the review's one retry asks the same reviewer again; the refusal stands when no retry fits.
final class ApprovalWithoutRead extends DomainException
{
    public function __construct(
        public readonly Verdict $refusal,
        // The proof the retry is asked for, because a Codex job has no tool that reads a file and can only cite a changed line.
        public readonly ApprovalProof $asked,
    ) {
        parent::__construct(match ($asked) {
            ApprovalProof::CheckoutRead => 'The reviewer approved without reading the change through the review tools.',
            ApprovalProof::ChangeCited => 'The reviewer approved without citing a line the change adds or removes.',
        });
    }

    // Only a first try whose reviewer can still give a proof on a retry, because one that cannot would only be refused again; a retry's refusal stands, because a review is asked again only once.
    public static function askedAgainIfFirst(Verdict $verdict, ResolvedModel $answering, ReviewRequest $request): Verdict
    {
        $proof = self::proofOnRetry($answering, $request);

        if (!$proof instanceof ApprovalProof || $request->conversation->askedAgain || !self::isUnread($verdict)) {
            return $verdict;
        }

        throw new self($verdict, $proof);
    }

    // The retry told what the refused approval lacked, so it is asked for the proof its reviewer can give.
    public function toldWhy(ReviewerConversation $retry): ReviewerConversation
    {
        return match ($this->asked) {
            ApprovalProof::CheckoutRead => $retry->toldToReadFirst(),
            ApprovalProof::ChangeCited => $retry->toldToCite(),
        };
    }

    // None for a Codex reviewer in the app's own process, because the review server's read rule holds it and no notice changes that; asked of the others, because a Claude Code reviewer's CLI can read the change and may only have skipped it on a diff small enough to judge from the prompt (#4790), and a Codex job may only have left out the citation its answer form asks for (#4791).
    private static function proofOnRetry(ResolvedModel $answering, ReviewRequest $request): ?ApprovalProof
    {
        return match (true) {
            Provider::ClaudeCode === $answering->provider => ApprovalProof::CheckoutRead,
            Provider::Codex === $answering->provider && JobRoute::takes($answering, $request) => ApprovalProof::ChangeCited,
            default => null,
        };
    }

    // By Intakt's own origin, because a reviewer's answer can never carry this id (Verdict::claimedFailureIds()).
    private static function isUnread(Verdict $verdict): bool
    {
        return $verdict->isIntakts() && Verdict::UNREAD_APPROVAL === array_first($verdict->findings)?->id;
    }
}
