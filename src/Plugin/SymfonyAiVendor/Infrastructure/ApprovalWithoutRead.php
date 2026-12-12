<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use DomainException;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\ReviewerConversation;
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

    // Only a first try whose reviewer can still give a proof on a retry ($proofOnRetry), because one that cannot would only be refused again; a retry's refusal stands, because a review is asked again only once.
    public static function askedAgainIfFirst(Verdict $verdict, ReviewerConversation $conversation, ?ApprovalProof $proofOnRetry): Verdict
    {
        if (!$proofOnRetry instanceof ApprovalProof || $conversation->askedAgain || !self::isUnread($verdict)) {
            return $verdict;
        }

        throw new self($verdict, $proofOnRetry);
    }

    // The retry told what the refused approval lacked, so it is asked for the proof its reviewer can give.
    public function toldWhy(ReviewerConversation $retry): ReviewerConversation
    {
        return match ($this->asked) {
            ApprovalProof::CheckoutRead => $retry->toldToReadFirst(),
            ApprovalProof::ChangeCited => $retry->toldToCite(),
        };
    }

    // By Intakt's own origin, because a reviewer's answer can never carry this id (Verdict::claimedFailureIds()).
    private static function isUnread(Verdict $verdict): bool
    {
        return $verdict->isIntakts() && Verdict::UNREAD_APPROVAL === array_first($verdict->findings)?->id;
    }
}
