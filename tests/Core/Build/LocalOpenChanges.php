<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Override;

// Lists every pull request a change_opened row of the project records as open, because LocalChangeOpening opens them on a local git remote, which never closes one; GitHubWatchReads lists the pull requests of an installed instance.
final readonly class LocalOpenChanges implements OpenChanges
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    #[Override]
    public function listOpen(string $project, ?string $validator): OpenChangeListing
    {
        $open = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::ChangeOpened) as $recorded) {
            $payload = PayloadFields::of($recorded);
            $change = $payload->text('change');
            $head = $payload->text('head');

            if ($project === $payload->text('project') && null !== $change && null !== $head) {
                $open[$change] = new OpenChange(new ChangeId($change), new CommitId($head), $recorded->recordedAt);
            }
        }

        return OpenChangeListing::listed(array_values($open), null);
    }
}
