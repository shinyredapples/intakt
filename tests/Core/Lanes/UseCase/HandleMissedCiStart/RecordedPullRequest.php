<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\HandleMissedCiStart;

use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiStartNudges;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Closure;
use Override;

// One pull request as the forge answers it, keeping every call, because a test must see how often it was read and nudged.
final class RecordedPullRequest implements CiStartNudges
{
    /** @var list<string> */
    public array $calls = [];
    public bool $readFails = false;
    public bool $nudgeFails = false;
    // Runs once while the pull request is read, so a test can force a newer look into the read's window.
    public ?Closure $duringRead = null;

    public function __construct(public BranchChangeState $state = BranchChangeState::Open)
    {
    }

    #[Override]
    public function stateOf(string $project, ChangeId $change): BranchChangeState
    {
        $this->calls[] = 'read '.$project.' '.$change->value;
        $during = $this->duringRead;
        $this->duringRead = null;
        if ($during instanceof Closure) {
            $during();
        }

        return $this->readFails ? throw new ForgeReadFailed('GitHub could not be reached.') : $this->state;
    }

    #[Override]
    public function nudge(string $project, ChangeId $change): void
    {
        $this->calls[] = 'nudge '.$project.' '.$change->value;

        if ($this->nudgeFails) {
            throw new ForgeWriteFailed('GitHub answered 502 to a write.');
        }
    }
}
