<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Dashboard\Domain\CancelledCiHead;
use Intakt\Core\Dashboard\Domain\FailingHead;
use Intakt\Core\Dashboard\Domain\HeadFault;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\RedCiCause;

// Payloads are read by field here, because the Watcher module writes its lines without payload classes, so the card needs nothing from it.
final readonly class LedgerFailingHeads
{
    public const array FAILED = [LedgerEventKind::HeadFailed, LedgerEventKind::HeadHandedOver];

    // WatcherLines::ALL split in two (a test holds the split to it). A later line of the watcher on the same pull request means its head was read or started since, or its pull request closed, so the failure no longer holds it.
    public const array SETTLED = [LedgerEventKind::HeadPending, LedgerEventKind::HeadRed, LedgerEventKind::RoundQueued, LedgerEventKind::HeadForgotten];

    // A round or a closed pull request ends the item, while a pending or red read is recorded before the stale check, which may fail again and keeps the failure count.
    public const array ENDED = [LedgerEventKind::RoundQueued, LedgerEventKind::HeadForgotten];

    public function __construct(private Ledger $ledger)
    {
    }

    /**
     * @return list<FailingHead>
     */
    public function now(): array
    {
        return $this->in($this->ledger->readInOrder());
    }

    /**
     * Both lists from one read, so a watcher line written meanwhile cannot put a pull request in both.
     *
     * @return array{list<FailingHead>, list<CancelledCiHead>}
     */
    public function snapshot(): array
    {
        $events = $this->ledger->readInOrder();

        return [$this->in($events), $this->cancelledIn($events)];
    }

    /**
     * @return list<CancelledCiHead>
     */
    public function cancelledNow(): array
    {
        return $this->cancelledIn($this->ledger->readInOrder());
    }

    // The watcher's newest line of a pull request decides, because a later pending, red, queued or forgotten line of it clears the cancellation.
    /**
     * @return list<CancelledCiHead>
     */
    private function cancelledIn(RecordedEvents $events): array
    {
        /** @var array<string, array<string, CancelledCiHead>> $cancelled */
        $cancelled = [];

        foreach ($events as $recorded) {
            $kind = $recorded->event->kind;

            if (!in_array($kind, WatcherLines::ALL, true)) {
                continue;
            }

            $payload = PayloadFields::of($recorded);
            $project = $payload->text('project');
            $change = $payload->text('change');

            if (null === $project || null === $change) {
                continue;
            }

            unset($cancelled[$project][$change]);
            $cancelled[$project] = ($cancelled[$project] ?? []) + $this->readableCancellation($kind, $project, $payload);
        }

        return array_merge(...array_map(array_values(...), array_values($cancelled)));
    }

    /**
     * @return list<FailingHead>
     */
    public function in(RecordedEvents $events): array
    {
        /** @var array<string, array<string, FailingHead>> $failing */
        $failing = [];
        /** @var array<string, array<string, ?string>> $handedOver */
        $handedOver = [];

        foreach ($events as $recorded) {
            $kind = $recorded->event->kind;

            if (!in_array($kind, WatcherLines::ALL, true)) {
                continue;
            }

            $payload = PayloadFields::of($recorded);
            $project = $payload->text('project');
            $change = $payload->text('change');

            if (null === $project || null === $change) {
                continue;
            }

            // Keyed by project, then pull request, so no name either side sends can make two keys meet.
            unset($failing[$project][$change]);
            $handedOver[$project][$change] = self::handedOverHead($kind, $payload->text('head'), $handedOver[$project][$change] ?? null);
            $failing[$project] = ($failing[$project] ?? []) + $this->readableFailure($kind, $project, $payload);
        }

        return $this->markHandedOver($failing, $handedOver);
    }

    // Kept through later lines of the same commit until the item ends, because a moved head is a new item that has not been handed over. Public for HeadBannerChain, so the lines the board picks for this reader follow the same rule.
    public static function handedOverHead(LedgerEventKind $kind, ?string $head, ?string $handedOver): ?string
    {
        return match (true) {
            null === $head => null,
            LedgerEventKind::HeadHandedOver === $kind => $head,
            in_array($kind, self::ENDED, true) => null,
            $head === $handedOver => $head,
            default => null,
        };
    }

    /**
     * @return array<string, CancelledCiHead>
     */
    private function readableCancellation(LedgerEventKind $kind, string $project, PayloadFields $payload): array
    {
        $change = $payload->text('change');
        $reason = $payload->text('reason');

        if (LedgerEventKind::HeadRed !== $kind || RedCiCause::CiCancelled->value !== $payload->text('cause') || null === $reason || null === $change) {
            return [];
        }

        return [$change => new CancelledCiHead($project, $change, $reason)];
    }

    /**
     * @return array<string, FailingHead>
     */
    private function readableFailure(LedgerEventKind $kind, string $project, PayloadFields $payload): array
    {
        $change = $payload->text('change');
        $cause = $payload->text('cause');
        $failures = $payload->number('failures');
        $retryAt = $this->momentOf($payload->text('retry_at'));

        if (!in_array($kind, self::FAILED, true) || null === $change || null === $cause || null === $failures || !$retryAt instanceof DateTimeImmutable) {
            return [];
        }

        return [$change => new FailingHead($project, $change, new HeadFault($cause, $failures, $retryAt))];
    }

    private function momentOf(?string $moment): ?DateTimeImmutable
    {
        // The parser throws on a NUL byte instead of refusing it, so such a moment is malformed before it is parsed.
        $parsed = null === $moment || str_contains($moment, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $moment, new DateTimeZone('UTC'));

        // The parser rolls an impossible calendar date over into the next month, so only a moment that formats back to the stored text counts.
        return false === $parsed || $parsed->format(DATE_ATOM) !== $moment ? null : $parsed;
    }

    /**
     * @param array<string, array<string, FailingHead>> $failing
     * @param array<string, array<string, ?string>>     $handedOver
     *
     * @return list<FailingHead>
     */
    private function markHandedOver(array $failing, array $handedOver): array
    {
        $heads = [];

        foreach ($failing as $project => $changes) {
            foreach ($changes as $change => $head) {
                $heads[] = null !== ($handedOver[$project][$change] ?? null) ? $head->handedOver() : $head;
            }
        }

        return $heads;
    }
}
