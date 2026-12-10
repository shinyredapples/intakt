<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\SharedHoldRecord;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineCeilingOverrides implements CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
    ) {
    }

    public function record(CeilingOverrideRecord $override): void
    {
        $this->entities->persist($override);
        $this->entities->flush();
        // The owner's command stores one override per run, so the row is not kept in the identity map.
        $this->entities->detach($override);
    }

    /**
     * Read before the command decides whether the override frees the account. The identities are listed, not a highest position, because a sequence hands out positions before commit: a row with a lower position can still be uncommitted and invisible here, and it is a decision the command never saw.
     *
     * @return list<int>
     */
    public function budgetBackOffsInEffect(DateTimeImmutable $at): array
    {
        /** @var list<array{position: int}> $rows */
        $rows = $this->entities->createQuery('SELECT h.position FROM '.SharedHoldRecord::class.' h WHERE h.hold = :hold AND h.until > :at ORDER BY h.position')
            ->setParameter('hold', SharedHold::BudgetBackOff)
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->getArrayResult();

        return array_map(static fn (array $row): int => (int) $row['position'], $rows);
    }

    /**
     * One transaction, so no start sees the override without the release or the release without the override; only the budget back-off rows the decision saw end, because a failure back-off has its own expiry and a later budget back-off is a new decision.
     *
     * @param list<int> $decidedOn positions read by budgetBackOffsInEffect()
     */
    public function recordEndingBudgetBackOff(CeilingOverrideRecord $override, array $decidedOn): int
    {
        /** @var int $ended */
        $ended = $this->entities->wrapInTransaction(function () use ($override, $decidedOn): int {
            $ended = [] === $decidedOn ? 0 : $this->entities->createQuery('UPDATE '.SharedHoldRecord::class.' h SET h.until = :at WHERE h.hold = :hold AND h.until > :at AND h.position IN (:positions)')
                ->setParameter('at', $override->placedAt, 'utc_datetime_immutable')
                ->setParameter('hold', SharedHold::BudgetBackOff)
                ->setParameter('positions', $decidedOn)
                ->execute();
            $this->entities->persist($override);

            return is_int($ended) ? $ended : 0;
        });
        $this->entities->detach($override);

        return $ended;
    }

    // Every placement still in force, not only the newest of each window, because the guard's forecast needs the older one that takes over when a newer one expires.
    #[Override]
    public function activeFor(Account $account, DateTimeImmutable $at): ActiveCeilingOverrides
    {
        // One statement for every window, because an override committed between two reads would pair one window's old ceiling with the other's new one.
        /** @var list<array{usageWindow: UsageWindow, ceiling: float|int|string, until: DateTimeImmutable}> $rows */
        $rows = $this->entities->createQuery(
            'SELECT o.usageWindow, o.ceiling, o.until FROM '.CeilingOverrideRecord::class.' o'
            .' WHERE o.provider = :provider AND o.account = :account AND o.placedAt <= :at AND o.until > :at'
            .' ORDER BY o.placedAt DESC, o.position DESC',
        )
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('at', $at, 'utc_datetime_immutable')
            ->getArrayResult();

        return new ActiveCeilingOverrides(array_map(static fn (array $row): array => ['window' => $row['usageWindow'], 'ceiling' => (float) $row['ceiling'], 'until' => $row['until']], $rows));
    }
}
