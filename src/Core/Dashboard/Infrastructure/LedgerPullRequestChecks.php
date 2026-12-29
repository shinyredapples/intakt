<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;

// From the watcher's `pull_request_check_measured` lines, only of pull requests still open: closed by the newest of its `head_forgotten` and `head_reopened` lines in the read, because a closed pull request's checks warn of nothing any more. Nested by project and canonical change rather than joined into one key, because a project name or an address may hold any separator.
final readonly class LedgerPullRequestChecks
{
    // Fewer than main's, because every open pull request has its own list.
    public const int LAST = 5;

    // The kinds in() reads, so a caller that reads the ledger by kind reads them all.
    public const array KINDS = [LedgerEventKind::PullRequestCheckMeasured, LedgerEventKind::HeadForgotten, LedgerEventKind::HeadReopened];

    public function __construct(
        private MeasuredCheckFields $measured = new MeasuredCheckFields(),
    ) {
    }

    /**
     * @param iterable<RecordedEvent> $events
     *
     * @return array<string, list<array{change: string, checks: list<array{run: int, attempt: int, completed_at: string, seconds: int}>}>>
     */
    public function in(iterable $events): array
    {
        $pulls = [];
        $closed = [];

        foreach ($events as $recorded) {
            match ($recorded->event->kind) {
                LedgerEventKind::PullRequestCheckMeasured => $this->measuredIn($pulls, PayloadFields::of($recorded)),
                LedgerEventKind::HeadForgotten, LedgerEventKind::HeadReopened => $this->closedIn($closed, $recorded),
                default => null,
            };
        }

        $byProject = [];

        foreach ($pulls as $project => $ofProject) {
            $open = $this->openOf($ofProject, $closed[$project] ?? []);

            if ([] !== $open) {
                $byProject[$project] = $open;
            }
        }

        return $byProject;
    }

    // Keyed by run and attempt, because watchers that do not share one lock store may each record the same attempt; the change keeps the spelling of its newest line.
    /**
     * @param array<string, array<string, array{change: string, checks: array<string, array{run: int, attempt: int, completed_at: string, seconds: int}>}>> $pulls
     */
    private function measuredIn(array &$pulls, PayloadFields $fields): void
    {
        $project = $fields->text('project');
        $change = $fields->text('change');
        $check = $this->measured->of($fields);

        if (in_array(null, [$project, $change, $check], true)) {
            return;
        }

        $canonical = ChangeAddress::canonical($change);
        $checks = $pulls[$project][$canonical]['checks'] ?? [];
        $checks[$check['run'].':'.$check['attempt']] = $check;
        $pulls[$project][$canonical] = ['change' => $change, 'checks' => $checks];
    }

    /**
     * @param array<string, array<string, bool>> $closed
     */
    private function closedIn(array &$closed, RecordedEvent $recorded): void
    {
        $fields = PayloadFields::of($recorded);
        $project = $fields->text('project');
        $change = $fields->text('change');

        if (null !== $project && null !== $change) {
            $closed[$project][ChangeAddress::canonical($change)] = LedgerEventKind::HeadForgotten === $recorded->event->kind;
        }
    }

    // The pull request whose check ended last first, so the one CI ran most recently leads; ties broken by the change, so the order is one.
    /**
     * @param array<string, array{change: string, checks: array<string, array{run: int, attempt: int, completed_at: string, seconds: int}>}> $pulls
     * @param array<string, bool>                                                                                                            $closed
     *
     * @return list<array{change: string, checks: list<array{run: int, attempt: int, completed_at: string, seconds: int}>}>
     */
    private function openOf(array $pulls, array $closed): array
    {
        $open = [];

        foreach ($pulls as $canonical => $pull) {
            if (true !== ($closed[$canonical] ?? false)) {
                $open[] = ['change' => $pull['change'], 'checks' => $this->measured->newest($pull['checks'], self::LAST)];
            }
        }

        usort($open, static fn (array $one, array $other): int => [$other['checks'][0]['completed_at'] ?? '', $one['change']] <=> [$one['checks'][0]['completed_at'] ?? '', $other['change']]);

        return $open;
    }
}
