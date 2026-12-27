<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeZone;
use SensitiveParameter;

// Only the two forms the pinned CLIs write, because a date guessed from any other wording could keep an account out for a day.
final readonly class CliPlanReset
{
    // The zone docker/job/review.sh sets, because Codex writes its reset in the job's local time and names no zone.
    private const string JOB_ZONE = 'UTC';

    private const string CODEX = '/\b[Tt]ry again at (?:([A-Z][a-z]{2} \d{1,2}[a-z]{2}, \d{4}) )?(\d{1,2}:\d{2} [AP]M)\.$/';

    private const string CLAUDE_CODE = '/ resets (?:([A-Z][a-z]{2} \d{1,2}), (?:(\d{4}), )?)?(\d{1,2}(:\d{2})?[ap]m) \(([^()]+)\)/';

    private const string FIVE_HOUR_LIMIT = '5-hour limit';

    // Because the CLI cuts the seconds and the vendor's clock may differ from this one, so a reset this close to a bound may lie on its other side.
    private const string SLACK = '5 minutes';

    // Longer than the slack, so the next job starts late enough after the time to tell tomorrow's reset from the one that came.
    private const string PAUSE_WHEN_UNSURE = '10 minutes';

    // With the job's start, because the message was written between it and now, and only that tells the day of a time that names none.
    public static function in(#[SensitiveParameter] string $message, DateTimeImmutable $now, DateTimeImmutable $jobStartedAt): ?DateTimeImmutable
    {
        $reset = self::namedByCodex($message, $jobStartedAt) ?? self::namedByClaudeCode($message, $now, $jobStartedAt);

        return $reset instanceof DateTimeImmutable && $reset > $now ? $reset : null;
    }

    // A missing day is the day the job started, because Codex leaves it out only for a reset on the day it writes the message: the day of the reading could be the next one and keep the account out for it. A message written after midnight then names no reset ahead, which costs one more job.
    private static function namedByCodex(#[SensitiveParameter] string $message, DateTimeImmutable $jobStartedAt): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::CODEX, $message, $named)) {
            return null;
        }

        $zone = new DateTimeZone(self::JOB_ZONE);
        $day = '' === $named[1] ? $jobStartedAt->setTimezone($zone)->format('M jS, Y') : $named[1];

        return self::exactly('M jS, Y g:i A', $day.' '.$named[2], $zone);
    }

    // A missing year is this one, because Claude Code leaves it out within the current one.
    private static function namedByClaudeCode(#[SensitiveParameter] string $message, DateTimeImmutable $now, DateTimeImmutable $jobStartedAt): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::CLAUDE_CODE, $message, $named)) {
            return null;
        }

        $zone = self::zone($named[5]);
        if (!$zone instanceof DateTimeZone) {
            return null;
        }

        $format = '' === $named[4] ? 'M j, Y, ga' : 'M j, Y, g:ia';
        $year = '' === $named[2] ? $now->setTimezone($zone)->format('Y') : $named[2];
        $isFiveHourLimit = str_contains($message, self::FIVE_HOUR_LIMIT);
        // The reading alone dates the 5-hour limit, because its reset is never further ahead than its window. Subtracted in UTC, because in a zone whose clocks just went forward PHP lands in the hour they left out and moves on instead of back.
        $earliest = $isFiveHourLimit ? $now : $jobStartedAt->setTimezone(new DateTimeZone('UTC'))->modify('-'.self::SLACK);
        $reset = '' === $named[1]
            ? self::firstFrom($earliest->setTimezone($zone), $format, $named[3])
            : self::exactly($format, sprintf('%s, %s, %s', $named[1], $year, $named[3]), $zone);

        if ($isFiveHourLimit) {
            return self::withinFiveHours($reset, $now);
        }

        return '' === $named[1] ? self::aheadOrUnsure($reset, $now) : $reset;
    }

    private static function zone(string $name): ?DateTimeZone
    {
        try {
            return new DateTimeZone($name);
        } catch (DateInvalidTimeZoneException) {
            return null;
        }
    }

    // Written back and compared, because PHP reads an impossible date such as February 30 as a later one.
    private static function exactly(string $format, string $text, DateTimeZone $zone): ?DateTimeImmutable
    {
        $read = DateTimeImmutable::createFromFormat('!'.$format, $text, $zone);

        return $read instanceof DateTimeImmutable && $read->format($format) === $text ? $read : null;
    }

    // Each day is read on its own, because the first may lack this time when its clocks went forward.
    private static function firstFrom(DateTimeImmutable $earliest, string $format, string $time): ?DateTimeImmutable
    {
        foreach ([$earliest, $earliest->modify('+1 day')] as $day) {
            $reset = self::exactly($format, $day->format('M j, Y').', '.$time, $earliest->getTimezone());
            if ($reset instanceof DateTimeImmutable && $reset >= $earliest) {
                return $reset;
            }
        }

        return null;
    }

    // None further ahead, because that limit resets within five hours: such a time without a day has passed, and such a date is not to be trusted.
    private static function withinFiveHours(?DateTimeImmutable $reset, DateTimeImmutable $now): ?DateTimeImmutable
    {
        return $reset instanceof DateTimeImmutable && $reset <= $now->modify('+5 hours')->modify('+'.self::SLACK) ? $reset : null;
    }

    // A time that passed since the job started is the reset that just came or, written after it, tomorrow's, and nothing tells which. A short pause, because a day would be lost when it came; it costs a usable account ten minutes, or a spent one a single job more, whose own start then settles the day.
    private static function aheadOrUnsure(?DateTimeImmutable $reset, DateTimeImmutable $now): ?DateTimeImmutable
    {
        return $reset instanceof DateTimeImmutable && $reset <= $now ? $now->modify('+'.self::PAUSE_WHEN_UNSURE) : $reset;
    }
}
