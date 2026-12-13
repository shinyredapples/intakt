<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Watcher\Contract\HeadPendingCause;

// The latest watcher line of a pull request decides, as in LedgerFailingHeads, so a head read again after a failure waits again and a queued round or a closed pull request ends the wait.
final readonly class LedgerWaitingHeads
{
    /**
     * @return list<array{project: string, change: string, decision: 'pending'|'red'|'waiting_for_head', read_again_at: ?string}>
     */
    public function in(RecordedEvents $events): array
    {
        $latest = [];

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
            $latest[$project][$change] = $this->waitOf($kind, $payload->text('cause'), $payload->text('read_again_at'));
        }

        return $this->waiting($latest);
    }

    // Since the first of an unbroken run of such lines, because the board shows how long the clone has failed to fetch the head, and any other watcher line of the pull request ends the run.
    /**
     * @return list<array{project: string, change: string, waiting_since: DateTimeImmutable, read_again_at: ?string}>
     */
    public function notFetchedIn(RecordedEvents $events): array
    {
        /** @var array<string, array{project: string, change: string, waiting_since: DateTimeImmutable, read_again_at: ?string}> $runs */
        $runs = [];
        /** @var array<string, ?string> $heads */
        $heads = [];

        foreach ($events as $recorded) {
            // The kind first, because only a watcher line's payload is worth decoding.
            if (!in_array($recorded->event->kind, WatcherLines::ALL, true)) {
                continue;
            }

            $payload = PayloadFields::of($recorded);
            $project = $payload->text('project');
            $change = $payload->text('change');

            if (null !== $project && null !== $change) {
                $key = json_encode([$project, $change], JSON_THROW_ON_ERROR);
                $runs = $this->notFetched($recorded->event->kind, $payload->text('cause')) ? [...$runs, $key => [
                    'project' => $project,
                    'change' => $change,
                    'waiting_since' => $this->runStart($heads[$key] ?? null, $payload->text('head'), $runs[$key]['waiting_since'] ?? null) ?? $recorded->recordedAt,
                    'read_again_at' => $this->momentOf($payload->text('read_again_at')),
                ]] : array_diff_key($runs, [$key => true]);
                $heads[$key] = $payload->text('head');
            }
        }

        return array_values($runs);
    }

    private function notFetched(LedgerEventKind $kind, ?string $cause): bool
    {
        return LedgerEventKind::HeadPending === $kind && HeadPendingCause::HeadNotFetched->value === $cause;
    }

    // Carried on only for the same commit, because a new head of the pull request starts a wait of its own.
    private function runStart(?string $previousHead, ?string $head, ?DateTimeImmutable $since): ?DateTimeImmutable
    {
        return null !== $head && $previousHead === $head ? $since : null;
    }

    /**
     * @return array{decision: 'pending'|'red'|'waiting_for_head', read_again_at: ?string}|null
     */
    private function waitOf(LedgerEventKind $kind, ?string $cause, ?string $readAgainAt): ?array
    {
        $decision = match ($kind) {
            // Told apart by the cause, because a head the clone could not fetch yet waits on the line of a pending head (#4724).
            LedgerEventKind::HeadPending => HeadPendingCause::HeadNotFetched->value === $cause ? 'waiting_for_head' : 'pending',
            LedgerEventKind::HeadRed => 'red',
            default => null,
        };

        return null === $decision ? null : ['decision' => $decision, 'read_again_at' => $this->momentOf($readAgainAt)];
    }

    // Names are strings again here, because PHP turns a project or pull request name of digits into an integer key.
    /**
     * @param array<array-key, array<array-key, array{decision: 'pending'|'red'|'waiting_for_head', read_again_at: ?string}|null>> $latest
     *
     * @return list<array{project: string, change: string, decision: 'pending'|'red'|'waiting_for_head', read_again_at: ?string}>
     */
    private function waiting(array $latest): array
    {
        $waiting = [];

        foreach ($latest as $project => $changes) {
            foreach (array_filter($changes) as $change => $wait) {
                $waiting[] = ['project' => strval($project), 'change' => strval($change)] + $wait;
            }
        }

        return $waiting;
    }

    // Parsed before it is passed on, so a malformed moment in a row reads as none instead of reaching the status as it was stored.
    private function momentOf(?string $moment): ?string
    {
        // The parser throws on a NUL byte instead of refusing it, so such a moment is malformed before it is parsed.
        $parsed = null === $moment || str_contains($moment, "\0") ? false : DateTimeImmutable::createFromFormat(DATE_ATOM, $moment, new DateTimeZone('UTC'));

        // The parser rolls an impossible calendar date over into the next month, so only a moment that formats back to the stored text counts.
        return false === $parsed || $parsed->format(DATE_ATOM) !== $moment ? null : $moment;
    }
}
