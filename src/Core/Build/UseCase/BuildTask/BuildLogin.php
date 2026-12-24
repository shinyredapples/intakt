<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\AccountLogins;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\NoAccountEnabled;
use Intakt\Core\Build\Contract\AutomatedBuilds;
use Intakt\Core\Build\Contract\BuildServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Stands between a build and the accounts, because the reviews use the same accounts: a login configured for them would otherwise reach a build, whose commands can read it.
final readonly class BuildLogin
{
    public function __construct(
        private AccountLogins $logins,
        #[Autowire(param: BuildServices::AUTOMATED_BUILDS)]
        private AutomatedBuilds $builds,
    ) {
    }

    // Refused before an account is picked, so no pick is recorded for a job that never starts.
    /**
     * @throws BuildLoginUnprotected
     * @throws EveryAccountCoolingDown
     * @throws EveryKeyRejected
     * @throws NoAccountEnabled
     */
    public function pick(): AccountLogin
    {
        return match ($this->builds) {
            AutomatedBuilds::Refused => throw new BuildLoginUnprotected(),
            AutomatedBuilds::WithADummyLogin => $this->logins->claudeCode(),
        };
    }
}
