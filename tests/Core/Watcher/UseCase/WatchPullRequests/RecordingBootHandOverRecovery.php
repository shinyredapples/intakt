<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Override;

// Keeps each change the pass asked about, in order, and fails for the ones a test names, as a forge read that fails does.
final class RecordingBootHandOverRecovery implements BootHandOverRecovery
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
            throw new ForgeReadFailed('The failed boot hand-over of '.$change->id->value.' could not be read.');
        }
    }
}
