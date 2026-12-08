<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Domain\WeeklyBuildShareRecord;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(WeeklyBuildShares::class)]
final readonly class DoctrineWeeklyBuildShares implements WeeklyBuildShares
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    #[Override]
    public function record(Account $account, float $share): void
    {
        $record = new WeeklyBuildShareRecord($account, $share);
        $this->entities->persist($record);
        $this->entities->flush();
        // A worker records one share per build for its whole life, so a stored row is not kept in its identity map.
        $this->entities->detach($record);
    }

    #[Override]
    public function medianShareOf(Account $account): ?float
    {
        return $this->middleOf($this->sortedSharesOf($account));
    }

    /**
     * @return list<float>
     */
    private function sortedSharesOf(Account $account): array
    {
        /** @var list<float|int|string> $shares */
        $shares = $this->entities->createQueryBuilder()
            ->select('sample.share')
            ->from(WeeklyBuildShareRecord::class, 'sample')
            ->where('sample.provider = :provider')
            ->andWhere('sample.account = :account')
            ->orderBy('sample.share', 'ASC')
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->getQuery()
            ->getSingleColumnResult();

        return array_map(floatval(...), $shares);
    }

    /**
     * @param list<float> $sorted
     */
    private function middleOf(array $sorted): ?float
    {
        $count = count($sorted);
        if (0 === $count) {
            return null;
        }

        $middle = intdiv($count, 2);
        if (1 === $count % 2) {
            return $sorted[$middle];
        }

        $lower = $sorted[$middle - 1];

        // Halving the gap instead of the sum keeps the mean finite for two shares near the float maximum.
        return $lower + ($sorted[$middle] - $lower) / 2;
    }
}
