<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Intakt\Core\Budget\Contract\BudgetServices;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// One flock on the data volume, because the kernel drops it when its process dies: a killed deploy leaves no owner behind, with no expiry or process id to judge.
final readonly class DeployOwnership
{
    private const string RESOURCE = 'intakt-deploy';

    public function __construct(
        #[Autowire(service: BudgetServices::DEPLOY_LOCKS)]
        private LockFactory $locks,
    ) {
    }

    // Not waited for, because a second deploy or an undrain must be refused at once rather than queue behind a deploy that runs for minutes.
    #[NoDiscard]
    public function claim(): ?LockInterface
    {
        // No lifetime, because a flock never expires and a deploy runs as long as its command does.
        $lock = $this->locks->createLock(self::RESOURCE, null);

        return $lock->acquire() ? $lock : null;
    }
}
