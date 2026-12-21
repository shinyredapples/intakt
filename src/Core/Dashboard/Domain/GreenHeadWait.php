<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Where the review of a green head without a published verdict stands, in the order a review moves.
enum GreenHeadWait: string
{
    // No round was started for the head: the review lane or a free review slot has not taken it.
    case WaitingToStart = 'waiting_to_start';
    // The round exists but no reviewer has been recorded for it yet.
    case Queued = 'queued';
    case InReview = 'in_review';
    // Judged, and the forge never took the verdict.
    case NotPublished = 'not_published';
    // Ended without the judge's call (a failed judging, no outcome in time), so no verdict exists to publish.
    case EndedWithoutVerdict = 'ended_without_verdict';

    public static function of(?ReviewedRound $round): self
    {
        return match (true) {
            !$round instanceof ReviewedRound => self::Queued,
            $round->isChecked() => self::NotPublished,
            $round->hasEnded() => self::EndedWithoutVerdict,
            default => self::InReview,
        };
    }
}
