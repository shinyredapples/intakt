<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\Subjects;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Core\Watcher\Domain\BootRetry;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Read from the head's own ledger lines and not from its pending row, because a restart, a relisting or a hand-back changes or removes that row while the retries of the head must stay bounded (issues #5401 and #5968).
final readonly class BootRetries
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Read by the subject index and not by the payload, because every green head asks on every tick; the second read runs only after a promised retry.
    public function of(string $project, OpenChange $head): BootRetry
    {
        $failures = array_filter([...$this->ledger->readOfKindAbout(LedgerEventKind::HeadRed, WatcherLineSubject::of($project, $head->id->value))], fn (RecordedEvent $line): bool => $this->isFailedBootOf($line, $project, $head));
        $promises = array_values(array_filter($failures, static fn (RecordedEvent $line): bool => !PayloadFields::of($line)->lacks('read_again_at')));

        if ([] === $promises) {
            return [] === $failures ? BootRetry::available() : BootRetry::spent();
        }

        return $this->outcomeOf($promises, $project, $head);
    }

    private function isFailedBootOf(RecordedEvent $line, string $project, OpenChange $head): bool
    {
        return LedgerEventKind::HeadRed === $line->event->kind && FailedBoot::CAUSE === PayloadFields::of($line)->text('cause') && $this->names($line, $project, $head);
    }

    // Only what follows the newest promise settles it, in append order, because the time of an earlier one has passed and the ledger keeps a line's time only to the second.
    /**
     * @param non-empty-list<RecordedEvent> $promises
     */
    private function outcomeOf(array $promises, string $project, OpenChange $head): BootRetry
    {
        $newest = array_last($promises);
        $since = $this->ledger->readOfKindsFrom($newest->id, new Subjects(WatcherLineSubject::of($project, $head->id->value)), LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued);
        $rounds = fn (RecordedEvent $line): bool => LedgerEventKind::RoundQueued === $line->event->kind && $this->names($line, $project, $head);
        $handBacks = fn (RecordedEvent $line): bool => HandedBackBoot::isRecordedBy($line) && $this->names($line, $project, $head);
        $settling = array_filter([...$since], static fn (RecordedEvent $line): bool => $rounds($line) || $handBacks($line));
        $first = array_first($settling);

        return match (true) {
            null === $first => BootRetry::owed($this->failureOf($newest), $this->dueAtOf($newest), $this->countOf($promises)),
            $handBacks($first) => BootRetry::exhausted($this->failureOf($first)),
            array_any($settling, $handBacks) => BootRetry::spent(),
            default => BootRetry::available($this->countOf($promises)),
        };
    }

    private function names(RecordedEvent $line, string $project, OpenChange $head): bool
    {
        $payload = PayloadFields::of($line);

        return $project === $payload->text('project') && $head->id->value === $payload->text('change') && $head->head->hash === $payload->text('head');
    }

    private function failureOf(RecordedEvent $line): FailedBoot
    {
        return new FailedBoot(PayloadFields::of($line)->text('reason') ?? 'the ledger line names no reason');
    }

    // The line's own moment for a time that cannot be read, because a promise without a readable time must be kept now and not wait for good.
    private function dueAtOf(RecordedEvent $promise): DateTimeImmutable
    {
        $dueAt = DateTimeImmutable::createFromFormat(DATE_ATOM, PayloadFields::of($promise)->text('read_again_at') ?? '', new DateTimeZone('UTC'));

        return false === $dueAt ? $promise->recordedAt : $dueAt;
    }

    // By their times and not by their lines, because red CI in between makes the watcher write the same promise a second time.
    /**
     * @param non-empty-list<RecordedEvent> $promises
     */
    private function countOf(array $promises): int
    {
        return count(array_unique(array_map(static fn (RecordedEvent $promise): string => PayloadFields::of($promise)->text('read_again_at') ?? '', $promises)));
    }
}
