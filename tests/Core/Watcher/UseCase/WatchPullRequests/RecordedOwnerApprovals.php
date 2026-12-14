<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\AwaitedOwnerApproval;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OwnerApprovals;

// The owner's answer per pull request, so a test approves one and makes the read of another fail as GitHub's does; a pull request without an answer is not approved.
final class RecordedOwnerApprovals implements OwnerApprovals
{
    /** @var list<string> */
    public array $approved = [];

    /** @var list<string> */
    public array $unreadable = [];

    public function approvesHead(string $project, ChangeId $change, AwaitedOwnerApproval $awaited): bool
    {
        if (in_array($change->value, $this->unreadable, true)) {
            throw new ForgeReadFailed('The comments of '.$change->value.' could not be read.');
        }

        return in_array($change->value, $this->approved, true);
    }
}
