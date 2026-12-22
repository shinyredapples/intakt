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
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Core\Watcher\Domain\BootRetry;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Plugin\Forge\Contract\OpenChange;

// Read from the head's own ledger lines and not from its pending row, because a restart, a relisting or a hand-back changes or removes that row while the head must still get at most one retry (issue #5401).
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
        $promise = array_find($failures, static fn (RecordedEvent $line): bool => !PayloadFields::of($line)->lacks('read_again_at'));

        if (!$promise instanceof RecordedEvent) {
            return [] === $failures ? BootRetry::available() : BootRetry::spent();
        }

        return $this->outcomeOf($promise, $project, $head);
    }

    private function isFailedBootOf(RecordedEvent $line, string $project, OpenChange $head): bool
    {
        return LedgerEventKind::HeadRed === $line->event->kind && FailedBoot::CAUSE === PayloadFields::of($line)->text('cause') && $this->names($line, $project, $head);
    }

    // The first line after the promise that settles it decides, in append order, because the ledger keeps a line's time only to the second.
    private function outcomeOf(RecordedEvent $promise, string $project, OpenChange $head): BootRetry
    {
        $since = $this->ledger->readOfKindsFrom($promise->id, new Subjects(WatcherLineSubject::of($project, $head->id->value)), LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued);

        foreach ($since as $line) {
            if (LedgerEventKind::RoundQueued === $line->event->kind && $this->names($line, $project, $head)) {
                return BootRetry::spent();
            }

            if ($this->isFailedBootOf($line, $project, $head) && PayloadFields::of($line)->lacks('read_again_at')) {
                return BootRetry::exhausted($this->failureOf($line));
            }
        }

        return BootRetry::owed($this->failureOf($promise), $this->dueAtOf($promise));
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
}
