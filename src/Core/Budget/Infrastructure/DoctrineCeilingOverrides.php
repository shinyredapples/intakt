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

    // Read before the command decides whether the override frees the account, because a hold placed after this read has a higher position and the decision never saw it.
    public function latestHoldPosition(): int
    {
        return (int) $this->entities->createQuery('SELECT MAX(h.position) FROM '.SharedHoldRecord::class.' h')->getSingleScalarResult();
    }

    // One transaction, so no start sees the override without the release or the release without the override; only the budget back-off rows up to the position the decision saw end, because a failure back-off has its own expiry and a later budget back-off is a new decision.
    public function recordEndingBudgetBackOff(CeilingOverrideRecord $override, int $decidedAtPosition): int
    {
        /** @var int $ended */
        $ended = $this->entities->wrapInTransaction(function () use ($override, $decidedAtPosition): int {
            $ended = $this->entities->createQuery('UPDATE '.SharedHoldRecord::class.' h SET h.until = :at WHERE h.hold = :hold AND h.until > :at AND h.position <= :position')
                ->setParameter('at', $override->placedAt, 'utc_datetime_immutable')
                ->setParameter('hold', SharedHold::BudgetBackOff)
                ->setParameter('position', $decidedAtPosition)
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
