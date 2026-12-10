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
    ) {
        parent::__construct('The reviewer approved without reading the change through the review tools.');
    }

    // Only a Claude Code reviewer's first try, because its CLI can read the change and skipped it on a diff small enough to judge from the prompt (#4790); a retry's refusal stands, because a review is asked again only once.
    public static function askedAgainIfFirst(Provider $provider, ReviewerConversation $conversation, Verdict $verdict): Verdict
    {
        if (Provider::ClaudeCode !== $provider || $conversation->askedAgain || !self::isUnread($verdict)) {
            return $verdict;
        }

        throw new self($verdict);
    }

    // By Intakt's own origin, because a reviewer's answer can never carry this id (Verdict::claimedFailureIds()).
    private static function isUnread(Verdict $verdict): bool
    {
        return $verdict->isIntakts() && Verdict::UNREAD_APPROVAL === array_first($verdict->findings)?->id;
    }
}
