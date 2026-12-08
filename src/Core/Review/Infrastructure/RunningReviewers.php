<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Contract\ActiveReviews;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(ActiveReviews::class)]
final readonly class RunningReviewers implements ActiveReviews
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    #[Override]
    public function count(): int
    {
        $running = $this->entities->createQueryBuilder()
            ->select('COUNT(reviewer)')
            ->from(RoundReviewer::class, 'reviewer')
            ->where('reviewer.state = :state')
            ->setParameter('state', ReviewerState::Running)
            ->getQuery()
            ->getSingleScalarResult();

        return is_numeric($running) ? (int) $running : 0;
    }
}
