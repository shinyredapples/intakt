<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\ActiveCeiling;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineCeilingOverrides implements CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    #[Override]
    public function place(CeilingOverrideRecord $override): void
    {
        $this->entities->persist($override);
        $this->entities->flush();
        $this->entities->detach($override);
    }

    #[Override]
    public function activeFor(Account $account): array
    {
        $now = $this->clock->now();
        $active = [];
        foreach (UsageWindow::cases() as $window) {
            $ceiling = $this->latestCeilingOf($account, $window, $now);
            if ($ceiling instanceof ActiveCeiling) {
                $active[$window->value] = $ceiling;
            }
        }

        return $active;
    }

    // The newest row decides even when an older one outlasts it, and the database is asked each time so a long-lived worker sees a write made by another process.
    private function latestCeilingOf(Account $account, UsageWindow $window, DateTimeImmutable $now): ?ActiveCeiling
    {
        /** @var list<array{ceiling: float|int|string, until: DateTimeImmutable}> $rows */
        $rows = $this->entities->createQueryBuilder()
            ->select('o.ceiling AS ceiling', 'o.until AS until')
            ->from(CeilingOverrideRecord::class, 'o')
            ->where('o.provider = :provider')
            ->andWhere('o.account = :account')
            ->andWhere('o.window = :window')
            ->orderBy('o.position', 'DESC')
            ->setMaxResults(1)
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('window', $window)
            ->getQuery()
            ->getResult();
        $latest = array_first($rows);

        return null !== $latest && $latest['until'] > $now ? new ActiveCeiling((float) $latest['ceiling'], $latest['until']) : null;
    }
}
