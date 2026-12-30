<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\RemoteCredential;
use NoDiscard;
use Override;
use SensitiveParameter;

// The real push to main goes to a local repository where the landing names the project's GitHub address, because a test must not reach GitHub; without the credential, because a repository on disk takes none.
final readonly class LocalRemoteMainAdvance implements MainAdvance
{
    public function __construct(
        private MainAdvance $main,
        private string $repository,
    ) {
    }

    #[Override]
    #[NoDiscard('a landing that did not reach main must not be recorded as one')]
    public function advance(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding
    {
        return $this->main->advance($landing, LocalRemote::standingFor($remote, $this->repository));
    }

    #[Override]
    #[NoDiscard('the answer is the only trace of a push whose response was lost')]
    public function standingOf(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding
    {
        return $this->main->standingOf($landing, LocalRemote::standingFor($remote, $this->repository));
    }
}
