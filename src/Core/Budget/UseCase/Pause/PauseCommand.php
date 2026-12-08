<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Pause;

use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'intakt:pause', description: 'Pause the whole install until a time: free build slots take no task and the start decision refuses new model calls, while approved heads still merge')]
final readonly class PauseCommand
{
    private const string LAST_END = '9999-12-31 23:59:59 UTC';

    public function __construct(
        private OwnerHolds $holds,
        private ClockInterface $clock,
    ) {
    }

    // Every owner control carries an expiry (docs/design/05-architecture/13-dashboard.md#controls), so the end is required; resume ends it early.
    public function __invoke(SymfonyStyle $io, #[Argument('When the pause ends by itself: a UTC time such as 2026-12-09T08:00, or a span from now such as "+2 hours"')] string $until): int
    {
        if ($this->namesAZoneOtherThanUtc($until)) {
            $io->error(sprintf('"%s" names a time zone other than UTC; give the end in UTC, such as 2026-12-09T08:00.', OutputFormatter::escape($until)));

            return Command::FAILURE;
        }

        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        try {
            $end = $now->modify($until);
        } catch (DateMalformedStringException) {
            $io->error(sprintf('"%s" is no time Intakt can read; give a UTC time such as 2026-12-09T08:00 or a span such as "+2 hours".', OutputFormatter::escape($until)));

            return Command::FAILURE;
        }

        if ($end <= $now) {
            $io->error(sprintf('The pause would end at %s UTC, which is not ahead of now; nothing was paused.', $end->format('Y-m-d H:i:s')));

            return Command::FAILURE;
        }

        // The databases store and compare the end as text with a four-digit year, so a later year would sort before today and the pause would never hold.
        if ($end > new DateTimeImmutable(self::LAST_END)) {
            $io->error(sprintf('The pause would end at %s UTC, after the last end Intakt can store (%s UTC); nothing was paused.', $end->format('Y-m-d H:i:s'), self::LAST_END));

            return Command::FAILURE;
        }

        $this->holds->place(SharedHold::Pause, $end);
        $io->success(sprintf('Paused until %s UTC: free build slots take no task and the start decision refuses new model calls, while approved heads still merge. intakt:resume ends it early.', $end->format('Y-m-d H:i:s')));

        return Command::SUCCESS;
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
