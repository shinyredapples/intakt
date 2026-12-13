<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;

// The board's failure and fetch-wait banners read only these lines, so their reads stay with the pull requests they show however long the ledger's history grows (#5020).
final readonly class HeadBannerLines
{
    // Newest first, because a pull request's newest line decides its banner and a decided one is then skipped by its subject without decoding; a line written before lines had a subject is decoded and keyed by the subject the watcher would write, so both meet.
    public function of(RecordedEvents $events): RecordedEvents
    {
        $lines = [...$events];
        /** @var array<string, HeadBannerChain> $chains */
        $chains = [];
        /** @var array<array-key, non-empty-list<array{int, string}>> $firsts */
        $firsts = [];

        for ($at = count($lines) - 1; $at >= 0; --$at) {
            $settled = $this->settledSubject($chains, $lines[$at]);
            $line = null === $settled ? $this->pullRequestLine($lines[$at]) : null;

            if (null !== $settled) {
                $firsts[$chains[$settled]->project][] = [$at, $settled];
            } elseif (null !== $line) {
                $firsts[$line['project']] = [[$at, $line['key']]];
                $chains[$line['key']] = $this->chainWith($chains[$line['key']] ?? null, $line, $at);
            }
        }

        return new RecordedEvents($this->keptLines($lines, $chains, $firsts));
    }

    // The watcher writes the subject from the same project and pull request as the payload, so an older line of a decided pull request needs no decoding.
    /**
     * @param array<string, HeadBannerChain> $chains
     */
    private function settledSubject(array $chains, RecordedEvent $recorded): ?string
    {
        $subject = $recorded->event->subject;

        return in_array($recorded->event->kind, WatcherLines::ALL, true) && null !== $subject && isset($chains[$subject]) && !$chains[$subject]->isOpen() ? $subject : null;
    }

    // A line without its pull request is skipped, as the banner readers skip it, so an older line of the pull request still decides.
    /**
     * @return array{key: string, project: string, kind: LedgerEventKind, payload: PayloadFields}|null
     */
    private function pullRequestLine(RecordedEvent $recorded): ?array
    {
        $kind = $recorded->event->kind;

        if (!in_array($kind, WatcherLines::ALL, true)) {
            return null;
        }

        $payload = PayloadFields::of($recorded);
        $project = $payload->text('project');
        $change = $payload->text('change');

        return null === $project || null === $change ? null : ['key' => WatcherLineSubject::of($project, $change), 'project' => $project, 'kind' => $kind, 'payload' => $payload];
    }

    /**
     * @param array{key: string, project: string, kind: LedgerEventKind, payload: PayloadFields} $line
     */
    private function chainWith(?HeadBannerChain $chain, array $line, int $at): HeadBannerChain
    {
        return $chain?->withOlder($at, $line['kind'], $line['payload']) ?? HeadBannerChain::startedBy($at, $line['kind'], $line['payload']);
    }

    // LedgerFailingHeads groups the failures by project in the order each project's first watcher line came, so a project with a failure keeps that line, and the newest line of its pull request so the line shows nothing it no longer holds.
    /**
     * @param list<RecordedEvent>                                  $lines
     * @param array<string, HeadBannerChain>                       $chains
     * @param array<array-key, non-empty-list<array{int, string}>> $firsts
     *
     * @return list<RecordedEvent>
     */
    private function keptLines(array $lines, array $chains, array $firsts): array
    {
        $kept = [];
        $failing = [];

        foreach ($chains as $chain) {
            foreach ($chain->kept() as $at) {
                $kept[$at] = true;
            }

            $failing[$chain->project] = ($failing[$chain->project] ?? false) || $chain->failsNow();
        }

        foreach ($firsts as $project => $candidates) {
            if ($failing[$project] ?? false) {
                [$at, $key] = $this->firstLine($lines, strval($project), $candidates);
                $kept[$at] = true;
                $kept[$chains[$key]->newest] = true;
            }
        }

        ksort($kept);

        return array_map(static fn (int $at): RecordedEvent => $lines[$at], array_keys($kept));
    }

    // A project's candidates for its first line, newest first: the oldest decoded line, then the undecoded lines of decided pull requests older than it. Only a failing project needs one, so only its undecoded candidates are decoded, oldest first, and the oldest that names a pull request of the project wins as it does in LedgerFailingHeads.
    /**
     * @param list<RecordedEvent>                $lines
     * @param non-empty-list<array{int, string}> $candidates
     *
     * @return array{int, string}
     */
    private function firstLine(array $lines, string $project, array $candidates): array
    {
        foreach (array_reverse(array_slice($candidates, 1)) as $candidate) {
            if ($project === ($this->pullRequestLine($lines[$candidate[0]])['project'] ?? null)) {
                return $candidate;
            }
        }

        return $candidates[0];
    }
}
