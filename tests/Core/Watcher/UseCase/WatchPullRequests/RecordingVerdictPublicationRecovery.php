<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\VerdictPublicationRecovery;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Override;

// A recorder instead of the stored rounds, so a pass test shows every open pull request is asked on every pass and that one failing change stops none of the others.
final class RecordingVerdictPublicationRecovery implements VerdictPublicationRecovery
{
    /** @var list<string> */
    public array $asked = [];
    /** @var list<string> */
    public array $failing = [];

    #[Override]
    public function recoverFor(string $project, OpenChange $change): void
    {
        $this->asked[] = $project.'#'.$change->id->value;
        if (in_array($change->id->value, $this->failing, true)) {
            throw new ForgeReadFailed('The verdict of '.$change->id->value.' could not be queued.');
        }
    }
}
