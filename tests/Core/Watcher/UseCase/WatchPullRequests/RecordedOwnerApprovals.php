<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// The owner's answer per pull request, so a test approves one and makes the read of another fail as GitHub's does; a pull request without an answer is not approved.
final class RecordedOwnerApprovals implements OwnerApprovals
{
    /** @var list<string> */
    public array $approved = [];

    /** @var list<string> */
    public array $unreadable = [];

    public function newestDecisionOn(string $project, ChangeId $change, CommitId $head): NewestOwnerDecision
    {
        if (in_array($change->value, $this->unreadable, true)) {
            throw new ForgeReadFailed('The comments of '.$change->value.' could not be read.');
        }

        return new NewestOwnerDecision(in_array($change->value, $this->approved, true) ? new OwnerHeadDecision(OwnerDecisionKind::Approval, new DateTimeImmutable('2026-11-02T09:30:00+00:00')) : null);
    }

    public function newestDecisionsOnEarlier(string $project, ChangeId $change, array $heads): array
    {
        return array_fill_keys(array_column($heads, 'hash'), new NewestOwnerDecision(null));
    }
}
