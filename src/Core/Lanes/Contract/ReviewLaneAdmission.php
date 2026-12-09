<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

use Doctrine\DBAL\Exception;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Lock\Exception\ExceptionInterface;

interface ReviewLaneAdmission
{
    // Only among the caller's heads, because the caller holds their change locks and must start each round itself; every candidate may get a slot, because no review slot count is configured yet. The admitted heads stay queued until each one's take succeeds in its round start's transaction.
    /**
     * @param list<OpenChange> $candidates
     *
     * @return list<AdmittedReviewHead>
     *
     * @throws Exception
     * @throws ExceptionInterface
     * @throws ForgeRateLimited
     */
    public function admitAmong(string $project, array $candidates): array;
}
