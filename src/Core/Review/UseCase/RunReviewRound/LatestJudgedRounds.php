<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Symfony\Component\Uid\Uuid;

// ReviewRounds::latestJudgedAt() for many landings at once, from one read of columns, because a list of landings must not load the diffs of their rounds or run a query for each.
final readonly class LatestJudgedRounds
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    // Keyed as the landings are, because a landed head no round judged is left out and the caller must still tell whose round each id is.
    /**
     * @param array<int, ChangeLanded> $landings
     *
     * @return array<int, string>
     */
    public function idsAt(string $project, array $landings): array
    {
        $judged = $this->judgedRoundsOf($project, $landings);
        $ids = [];
        foreach ($landings as $key => $landed) {
            $ofChange = SpellingsOfChange::newestFirst($judged[ChangeAddress::canonical($landed->change)] ?? [], static fn (array $row): string => $row['change'], $landed->change);
            // Stops at the first match, because an older identity with an invalid commit fails to decode and must not hide the answer a newer round gives.
            $latest = array_find($ofChange, static fn (array $row): bool => VerdictIdentity::headHashOfRecorded($row['identity']) === $landed->reviewedHead);
            if (null !== $latest) {
                $ids[$key] = $latest['id']->toRfc4122();
            }
        }

        return $ids;
    }

    // Iterated and grouped by the canonical address, because every spelling of a change counts and the project's other rounds must not stay in memory.
    /**
     * @param array<int, ChangeLanded> $landings
     *
     * @return array<string, list<array{id: Uuid, change: string, identity: string}>>
     */
    private function judgedRoundsOf(string $project, array $landings): array
    {
        $judged = [];
        foreach ($landings as $landed) {
            $judged[ChangeAddress::canonical($landed->change)] = [];
        }

        /** @var iterable<array{id: Uuid, change: string, identity: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.id AS id, r.change.change AS change, r.identity AS identity FROM %s r WHERE r.subject.project = :project AND r.state = :judged ORDER BY r.change.number DESC', ReviewRound::class))
            ->setParameter('project', $project)
            ->setParameter('judged', RoundState::Judged->value)
            ->toIterable(hydrationMode: Query::HYDRATE_ARRAY);

        foreach ($rows as $row) {
            $change = ChangeAddress::canonical($row['change']);
            if (isset($judged[$change])) {
                $judged[$change][] = $row;
            }
        }

        return $judged;
    }
}
