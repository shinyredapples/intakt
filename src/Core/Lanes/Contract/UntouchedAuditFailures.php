<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// A contract of the lanes, because the rule that decides whether a head and its tested base hold the audit's inputs as main does also marks the blockers and has one home.
interface UntouchedAuditFailures
{
    // The latest failure, or null while fewer than two distinct open heads show one, because one head alone could fail for a reason of its own.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     * @throws ChangeNotFound
     */
    public function latestOn(string $project, ForgeBranch $main): ?DateTimeImmutable;
}
