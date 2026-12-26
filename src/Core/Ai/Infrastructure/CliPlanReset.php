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

    public static function in(#[SensitiveParameter] string $message, DateTimeImmutable $now): ?DateTimeImmutable
    {
        $reset = self::namedByCodex($message, $now) ?? self::namedByClaudeCode($message, $now);

        return $reset instanceof DateTimeImmutable && $reset > $now ? $reset : null;
    }

    // A missing day is today, because Codex leaves it out only for a reset on the day it writes the message.
    private static function namedByCodex(#[SensitiveParameter] string $message, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::CODEX, $message, $named)) {
            return null;
        }

        $zone = new DateTimeZone(self::JOB_ZONE);
        $day = '' === $named[1] ? $now->setTimezone($zone)->format('M jS, Y') : $named[1];

        return self::exactly('M jS, Y g:i A', $day.' '.$named[2], $zone);
    }

    // A missing year is this one and a missing day the next such time, because Claude Code leaves the year out within the current one and the day out within the next 24 hours.
    private static function namedByClaudeCode(#[SensitiveParameter] string $message, DateTimeImmutable $now): ?DateTimeImmutable
    {
        if (1 !== preg_match(self::CLAUDE_CODE, $message, $named)) {
            return null;
        }

        $zone = self::zone($named[5]);
        if (!$zone instanceof DateTimeZone) {
            return null;
        }

        $today = $now->setTimezone($zone);
        $day = '' === $named[1] ? $today->format('M j') : $named[1];
        $year = '' === $named[2] ? $today->format('Y') : $named[2];
        $reset = self::exactly('' === $named[4] ? 'M j, Y, ga' : 'M j, Y, g:ia', sprintf('%s, %s, %s', $day, $year, $named[3]), $zone);

        // A time that passed within the hour is the reset that just came, not tomorrow's, because the CLI cuts the seconds and a day's wait would be far too long.
        return '' === $named[1] && $reset instanceof DateTimeImmutable && $reset <= $now->modify('-1 hour') ? $reset->modify('+1 day') : $reset;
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
}
