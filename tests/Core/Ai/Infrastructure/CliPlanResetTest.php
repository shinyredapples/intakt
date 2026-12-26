<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ai\Infrastructure\CliPlanReset;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CliPlanReset::class)]
final class CliPlanResetTest extends TestCase
{
    // The Claude Code texts have the forms the pinned CLI wrote when a local server answered it with a limit, because its source is not published.
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function resetsAhead(): iterable
    {
        yield 'Codex, another day' => ['You’ve hit your usage limit. Visit https://chatgpt.com/settings/usage to purchase more credits or try again at Jan 2nd, 2027 9:00 AM.', '2027-01-02T09:00:00+00:00'];
        yield 'Codex, a day of the teens' => ['You\'ve hit your usage limit. Try again at Jan 11th, 2027 12:05 AM.', '2027-01-11T00:05:00+00:00'];
        yield 'Codex, the same day' => ['You’ve hit your usage limit. Try again at 3:00 PM.', '2026-12-26T15:00:00+00:00'];
        yield 'Codex, one model' => ['You’ve hit your usage limit for gpt-5.3-codex. Switch to another model now, or try again at 12:30 PM.', '2026-12-26T12:30:00+00:00'];
        yield 'Claude Code, later the same day' => ['You\'ve hit your 5-hour limit · resets 12pm (UTC)', '2026-12-26T12:00:00+00:00'];
        yield 'Claude Code, with minutes' => ['You\'ve hit your 5-hour limit · resets 11:30am (UTC)', '2026-12-26T11:30:00+00:00'];
        yield 'Claude Code, after midnight' => ['You\'ve hit your 5-hour limit · resets 5am (UTC)', '2026-12-27T05:00:00+00:00'];
        yield 'Claude Code, another day' => ['You\'ve hit your weekly limit · resets Dec 29, 6am (UTC)', '2026-12-29T06:00:00+00:00'];
        yield 'Claude Code, another year' => ['You\'ve hit your weekly limit · resets Jan 3, 2027, 6:05am (UTC)', '2027-01-03T06:05:00+00:00'];
        yield 'Claude Code, another zone' => ['You\'ve hit your weekly limit · resets Dec 29, 7am (Europe/Berlin)', '2026-12-29T06:00:00+00:00'];
    }

    #[DataProvider('resetsAhead')]
    public function testAResetAheadIsReadFromTheMessage(string $message, string $reset): void
    {
        self::assertSame($reset, CliPlanReset::in($message, $this->now())?->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM));
    }

    // Also the very minute and a time that just passed, because neither is ahead and read as tomorrow's it would cool an account for a day.
    /**
     * @return iterable<string, array{string}>
     */
    public static function messagesWithoutAResetAhead(): iterable
    {
        yield 'no date' => ['You’ve hit your usage limit. Try again later.'];
        yield 'nothing at all' => [''];
        yield 'a relative wait' => ['You\'ve hit your usage limit. Try again in 3 days.'];
        yield 'an unknown form' => ['You\'ve hit your usage limit. Try again at 2027-01-02 09:00.'];
        yield 'a day the month does not have' => ['You\'ve hit your usage limit. Try again at Feb 30th, 2027 9:00 AM.'];
        yield 'an unknown month' => ['You\'ve hit your usage limit. Try again at Foo 2nd, 2027 9:00 AM.'];
        yield 'an hour the clock does not have' => ['You\'ve hit your usage limit. Try again at Jan 2nd, 2027 13:00 PM.'];
        yield 'a date that is not the end of the message' => ['You\'ve hit your usage limit for try again at 3:00 PM. Try again later.'];
        yield 'a past date' => ['You\'ve hit your usage limit. Try again at Dec 25th, 2026 9:00 AM.'];
        yield 'a past time of the same day' => ['You\'ve hit your usage limit. Try again at 9:00 AM.'];
        yield 'this very minute' => ['You\'ve hit your usage limit. Try again at 10:00 AM.'];
        yield 'Claude Code, no date' => ['You\'ve hit your 5-hour limit'];
        yield 'Claude Code, a redacted date' => ['You\'ve hit your 5-hour limit · resets <time> (<zone>)'];
        yield 'Claude Code, no zone' => ['You\'ve hit your 5-hour limit · resets 12pm'];
        yield 'Claude Code, an unknown zone' => ['You\'ve hit your 5-hour limit · resets 12pm (Nowhere/City)'];
        yield 'Claude Code, a day the month does not have' => ['You\'ve hit your weekly limit · resets Feb 30, 2027, 6am (UTC)'];
        yield 'Claude Code, an hour the clock does not have' => ['You\'ve hit your 5-hour limit · resets 13pm (UTC)'];
        yield 'Claude Code, a past date' => ['You\'ve hit your weekly limit · resets Dec 25, 6am (UTC)'];
        yield 'Claude Code, this very minute' => ['You\'ve hit your 5-hour limit · resets 10am (UTC)'];
        yield 'Claude Code, a time that just passed' => ['You\'ve hit your 5-hour limit · resets 9:01am (UTC)'];
    }

    #[DataProvider('messagesWithoutAResetAhead')]
    public function testAMessageWithoutAReadableResetAheadNamesNone(string $message): void
    {
        self::assertNull(CliPlanReset::in($message, $this->now()));
    }

    // Under another default zone, because the CLI wrote the time in the job's zone and not in that of the app that reads it.
    public function testACodexResetIsReadInTheJobsZoneWhateverZoneTheAppRunsIn(): void
    {
        $zone = date_default_timezone_get();
        date_default_timezone_set('Pacific/Auckland');
        try {
            $reset = CliPlanReset::in('You\'ve hit your usage limit. Try again at 3:00 PM.', $this->now()->setTimezone(new DateTimeZone('Pacific/Auckland')));
        } finally {
            date_default_timezone_set($zone);
        }

        self::assertSame('2026-12-26T15:00:00+00:00', $reset?->format(DATE_ATOM));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-26T10:00:00+00:00');
    }
}
