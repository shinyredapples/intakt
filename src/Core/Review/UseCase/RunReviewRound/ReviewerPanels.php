<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final readonly class ReviewerPanels
{
    public function __construct(private EntityManagerInterface $entities)
    {
    }

    // As columns, because another worker may have changed the reviewers since this worker loaded them, and a loaded round would bring its whole diff.
    /**
     * @throws Exception
     */
    public function of(string $reviewerId): ?PanelState
    {
        /** @var list<array{id: Uuid, checkout: string, state: ReviewerState, failure: ?string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT round.id AS id, round.subject.checkoutRoot AS checkout, panelist.state AS state, panelist.failure AS failure FROM %s reviewer JOIN reviewer.round round JOIN round.reviewers panelist WHERE reviewer.id = :reviewer', RoundReviewer::class))
            ->setParameter('reviewer', $reviewerId, UuidType::NAME)
            ->getArrayResult();

        return [] === $rows ? null : new PanelState(
            $rows[0]['id'],
            $rows[0]['checkout'],
            array_any($rows, static fn (array $row): bool => RoundReviewer::isEndOfReplacedHead($row['state'], $row['failure'])),
            array_all($rows, static fn (array $row): bool => $row['state']->isFinished()),
        );
    }
}
