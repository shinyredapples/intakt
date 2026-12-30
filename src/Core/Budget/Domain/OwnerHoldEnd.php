<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Budget\Contract\SharedHold;
use Symfony\Component\Clock\ClockInterface;

// Every owner control carries an expiry (docs/design/05-architecture/13-dashboard.md#controls), so pause and drain read their end by one rule.
final readonly class OwnerHoldEnd
{
    public function __construct(
        private ClockInterface $clock,
    ) {
    }

    // The databases store and compare an end as text with a four-digit year, so a later one would sort before today and the hold would never hold. A hold with this end never ends by itself.
    public static function last(): DateTimeImmutable
    {
        return new DateTimeImmutable('9999-12-31T23:59:59Z');
    }

    public function read(SharedHold $hold, string $until): DateTimeImmutable
    {
        if ($this->namesAZoneOtherThanUtc($until)) {
            throw new OwnerHoldEndRefused(sprintf('"%s" names a time zone other than UTC; give the end in UTC, such as 2026-12-09T08:00.', $until));
        }

        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        try {
            $end = $now->modify($until);
        } catch (DateMalformedStringException) {
            throw new OwnerHoldEndRefused(sprintf('"%s" is no time Intakt can read; give a UTC time such as 2026-12-09T08:00 or a span such as "+2 hours".', $until));
        }

        // modify() carries an impossible date (February 29 of a common year, hour 24) over to the next valid one, which would silently move the end.
        if (0 < date_parse($until)['warning_count']) {
            throw new OwnerHoldEndRefused(sprintf('"%s" is not a real date and time; give a UTC time such as 2026-12-09T08:00.', $until));
        }

        // The databases keep whole seconds, so an end inside the current second would be stored as already over.
        $end = $end->setTimestamp($end->getTimestamp());
        if ($end <= $now) {
            throw new OwnerHoldEndRefused(sprintf('The %s would end at %s UTC, which is not ahead of now; nothing was placed.', $hold->value, $end->format('Y-m-d H:i:s')));
        }

        if ($end > self::last()) {
            throw new OwnerHoldEndRefused(sprintf('The %s would end at %s UTC, after the year %s, the last one Intakt can store; nothing was placed.', $hold->value, $end->format('Y-m-d H:i:s'), self::last()->format('Y')));
        }

        return $end;
    }

    // modify() reads a time zone in the text but keeps the clock's, so "08:00+02:00" would silently mean 08:00 UTC.
    private function namesAZoneOtherThanUtc(string $until): bool
    {
        $parsed = date_parse($until);
        if (true !== $parsed['is_localtime']) {
            return false;
        }

        $utcOffset = 0 === ($parsed['zone'] ?? null) && true !== ($parsed['is_dst'] ?? null);

        return !$utcOffset && 'UTC' !== ($parsed['tz_id'] ?? null);
    }
}
