<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Domain\RoundState;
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

    // Null for a finished reviewer, whose delivery starts no attempt. With the stored tier, because the review runs on it also after the project's panel changed. As columns, because the caller has not taken the reviewer yet and a loaded round would bring its whole diff.
    /**
     * @return array{project: string, tier: Tier}|null
     */
    public function unfinishedReviewer(string $reviewerId): ?array
    {
        /** @var list<array{project: string, tier: Tier, state: ReviewerState}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT round.subject.project AS project, reviewer.tier AS tier, reviewer.state AS state FROM %s reviewer JOIN reviewer.round round WHERE reviewer.id = :reviewer', RoundReviewer::class))
            ->setParameter('reviewer', $reviewerId, UuidType::NAME)
            ->getArrayResult();
        $reviewer = array_first($rows);

        return null === $reviewer || $reviewer['state']->isFinished() ? null : ['project' => $reviewer['project'], 'tier' => $reviewer['tier']];
    }

    // Loaded fresh, because another worker may have moved them since; the round itself stays an unloaded proxy, because it would bring its whole diff.
    /**
     * @return list<RoundReviewer>
     */
    public function reviewersInRoundOf(Uuid $reviewerId): array
    {
        $this->entities->clear();

        /** @var list<RoundReviewer> $reviewers */
        $reviewers = $this->entities->createQuery(sprintf('SELECT panelist FROM %1$s panelist WHERE panelist.round = (SELECT IDENTITY(reviewer.round) FROM %1$s reviewer WHERE reviewer.id = :reviewer)', RoundReviewer::class))
            ->setParameter('reviewer', $reviewerId, UuidType::NAME)
            ->getResult();

        return $reviewers;
    }

    // Collecting rounds only, because an ended reviewer keeps its round there, so no judged round is read; each round ended this way stays in the read for good.
    /**
     * @return array<string, true>
     *
     * @throws Exception
     */
    public function roundsEndedWithReplacedHead(): array
    {
        /** @var list<array{id: Uuid, state: ReviewerState, failure: ?string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT round.id AS id, panelist.state AS state, panelist.failure AS failure FROM %s panelist JOIN panelist.round round WHERE round.state = :collecting', RoundReviewer::class))
            ->setParameter('collecting', RoundState::Collecting)
            ->getArrayResult();
        $ended = array_filter($rows, static fn (array $row): bool => RoundReviewer::isEndOfReplacedHead($row['state'], $row['failure']));

        return array_fill_keys(array_map(static fn (array $row): string => $row['id']->toRfc4122(), $ended), true);
    }
}
