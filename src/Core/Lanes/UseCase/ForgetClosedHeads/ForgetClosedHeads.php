<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ForgetClosedHeads;

use Doctrine\DBAL\Exception;
use Intakt\Core\Lanes\Contract\ClosedChangeCleanup;
use Intakt\Core\Lanes\Infrastructure\ClosedChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Psr\Log\LoggerInterface;

// A closed pull request gets no review, so its entry must not hold the review cap.
final readonly class ForgetClosedHeads implements ClosedChangeCleanup
{
    public function __construct(
        private ClosedChangeHeads $closed,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<ChangeId> $open
     * @param list<ChangeId> $knownClosed
     */
    public function forgetClosed(string $project, array $open, array $knownClosed): void
    {
        try {
            $this->closed->forget($project, $open, $knownClosed);
        } catch (Exception $failure) {
            $this->logger->error('Could not take the closed pull requests out of the review lane.', ['project' => $project, 'exception' => $failure]);

            throw $failure;
        }
    }
}
