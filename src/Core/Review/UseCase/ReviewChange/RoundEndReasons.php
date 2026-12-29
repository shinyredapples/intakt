<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Review\Domain\RoundReviewer;

// The plain words of a blocked end, in one place, because the command and the tool print the same reason.
final readonly class RoundEndReasons
{
    public const string JUDGING_FAILED = 'the judging failed';

    public const string NO_OUTCOME_IN_TIME = 'no outcome in time';

    public const string REPLAY = 'a replay never counts as a verdict: this round plays a recorded review back';

    public function judgingFailed(): string
    {
        return self::JUDGING_FAILED;
    }

    public function providerBusy(): string
    {
        return self::NO_OUTCOME_IN_TIME.': the provider limited a demo reviewer\'s calls, so the judging was not waited for';
    }

    public function replay(): string
    {
        return self::REPLAY;
    }

    // The reviewer's own words, so the round and the reviewer that ended it never give two reasons for one push.
    public function headReplaced(): string
    {
        return RoundReviewer::HEAD_REPLACED;
    }

    public function noOutcomeInTime(int $seconds): string
    {
        return self::NO_OUTCOME_IN_TIME.': the round did not end within '.$seconds.' seconds; if no worker runs, start one with "messenger:consume async", then review again';
    }
}
