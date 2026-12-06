<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Doctrine\DBAL\Connection;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\HeadFailure;
use Intakt\Plugin\Forge\Contract\CiStartNudge;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

// A head whose push started no run is nudged once, then handed to the maintainer once, because no head waits for CI forever: docs/design/05-architecture/08-merge.md.
final readonly class MissedCiStarts
{
    public const string CAUSE = 'ci_start_missed';
    public const string CLOSED = 'ci_start_pull_request_closed';
    public const string LEFT_CLOSED = 'ci_start_nudge_left_closed';

    public function __construct(
        private PendingHeads $pending,
        private CiStartNudges $nudges,
        private WatcherLedger $ledger,
        private Connection $connection,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function handle(string $project, HeadDecision $decision): void
    {
        if (HeadAdmission::MissedStart !== $decision->admission) {
            return;
        }

        $this->pending->waitOf($project, $decision->change)->wasNudged() ? $this->handOver($project, $decision, self::CAUSE) : $this->nudge($project, $decision);
    }

    // Marked with the line, in one transaction, because a head marked without its line is never handed over and a line without the mark would be written again.
    private function handOver(string $project, HeadDecision $decision, string $cause): void
    {
        $failure = new HeadFailure($project, $decision->change, $cause);

        $this->connection->transactional(function () use ($failure, $project, $decision): void {
            if ($this->pending->markHandedOver($project, $decision->change)) {
                $this->ledger->headHandedOver($failure, 1, $this->clock->now());
            }
        });
    }

    // Marked after the nudge, because a nudge the forge refused must be tried again, while one that started nothing must not be sent twice.
    private function nudge(string $project, HeadDecision $decision): void
    {
        $outcome = $this->nudges->nudge($decision->change);
        $this->logger->info('Nudged the forge for a head whose push started no run.', ['project' => $project, 'change' => $decision->change->id->value, 'head' => $decision->change->head->hash, 'outcome' => $outcome->value]);

        match ($outcome) {
            CiStartNudge::Sent => $this->pending->markNudged($project, $decision->change),
            CiStartNudge::HeadMoved => null,
            CiStartNudge::NotOpen => $this->handOver($project, $decision, self::CLOSED),
            // Handed over now, because the closed pull request leaves the open listing and its row would be forgotten before a later tick could repair it.
            CiStartNudge::LeftClosed => $this->handOver($project, $decision, self::LEFT_CLOSED),
        };
    }
}
