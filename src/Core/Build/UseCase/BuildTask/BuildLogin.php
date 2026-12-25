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

// Because a login configured for the reviews would otherwise sign a build in, whose commands cannot read it but can still spend it through the job's gateway, and no real login has been tried there (#5877).
final readonly class BuildLogin
{
    public function __construct(
        private AccountLogins $logins,
        #[Autowire(param: BuildServices::AUTOMATED_BUILDS)]
        private AutomatedBuilds $builds,
    ) {
    }

    // Before an account is picked, so no pick is recorded for a job that never starts.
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
