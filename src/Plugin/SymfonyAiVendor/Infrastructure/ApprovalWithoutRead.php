<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use DomainException;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\Verdict;

// Thrown instead of returning the refusal on a first try, so the review's one retry asks the same reviewer again; the refusal stands when no retry fits.
final class ApprovalWithoutRead extends DomainException
{
    public function __construct(
        public readonly Verdict $refusal,
        // Set for a Codex job, whose proof is a cited changed line, so its retry is told to cite instead of to read.
        public readonly bool $uncited = false,
    ) {
        parent::__construct($uncited ? 'The reviewer approved without citing a line the change adds or removes.' : 'The reviewer approved without reading the change through the review tools.');
    }

    // Only a Claude Code reviewer's first try, because its CLI can read the change and skipped it on a diff small enough to judge from the prompt (#4790), and a Codex job's, because it may only have left out the citation its answer form asks for (#4791); a Codex reviewer in the app's own process is held to the review server's read rule, which no reminder changes. A retry's refusal stands, because a review is asked again only once.
    public static function askedAgainIfFirst(Provider $provider, bool $inAJob, ReviewerConversation $conversation, Verdict $verdict): Verdict
    {
        $uncited = Provider::Codex === $provider && $inAJob;

        if ((Provider::ClaudeCode !== $provider && !$uncited) || $conversation->askedAgain || !self::isUnread($verdict)) {
            return $verdict;
        }

        throw new self($verdict, $uncited);
    }

    // The retry told what the refused approval lacked, so it is asked for the proof its provider can give.
    public function toldWhy(ReviewerConversation $retry): ReviewerConversation
    {
        return $this->uncited ? $retry->toldToCite() : $retry->toldToReadFirst();
    }

    // By Intakt's own origin, because a reviewer's answer can never carry this id (Verdict::claimedFailureIds()).
    private static function isUnread(Verdict $verdict): bool
    {
        return $verdict->isIntakts() && Verdict::UNREAD_APPROVAL === array_first($verdict->findings)?->id;
    }
}
