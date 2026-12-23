<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// The stages in the order a review moves, so the status says where a green head without a published verdict is stuck, because the owner acts differently on a head nobody took and on a verdict the forge never received.
enum GreenHeadWait: string
{
    case WaitingToStart = 'waiting_to_start';
    case Queued = 'queued';
    case InReview = 'in_review';
    case NotPublished = 'not_published';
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

    public function plainWords(): string
    {
        return match ($this) {
            self::WaitingToStart => 'waiting to start',
            self::Queued => 'queued for review',
            self::InReview => 'in review',
            self::NotPublished => 'judged, verdict not published',
            self::EndedWithoutVerdict => 'review ended without a verdict',
        };
    }
}
