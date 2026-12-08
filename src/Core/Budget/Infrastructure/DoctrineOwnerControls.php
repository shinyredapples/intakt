<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\CeilingOverride;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\CeilingOverrides;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\OwnerHoldRecord;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(OwnerControls::class)]
#[AsAlias(CeilingOverrides::class)]
final readonly class DoctrineOwnerControls implements OwnerControls, CeilingOverrides
{
    public function __construct(
        private EntityManagerInterface $entities,
        private ClockInterface $clock,
    ) {
    }

    #[Override]
    public function pause(?DateTimeImmutable $until): void
    {
        if ([] !== $this->standing(SharedHold::Pause)) {
            return;
        }

        $this->place(SharedHold::Pause, $until);
    }

    #[Override]
    public function resume(): void
    {
        $this->endAll(SharedHold::Pause);
    }

    #[Override]
    public function drain(): bool
    {
        if ([] !== $this->standing(SharedHold::Drain)) {
            return false;
        }

        $this->place(SharedHold::Drain, null);

        return true;
    }

    #[Override]
    public function undrain(): void
    {
        $this->endAll(SharedHold::Drain);
    }

    #[Override]
    public function overrideCeiling(CeilingOverride $override): void
    {
        $now = $this->clock->now();
        if ($override->percent <= 0.0 || $override->percent > 100.0) {
            throw CeilingOverrideRefused::percent($override->percent);
        }

        if ($override->until <= $now) {
            throw CeilingOverrideRefused::expiry();
        }

        $this->entities->persist(new CeilingOverrideRecord($override->account, $override->window, $override->percent, $override->until, $now));
        $this->entities->flush();
    }

    #[Override]
    public function drainedSince(): ?DateTimeImmutable
    {
        $placed = array_map(static fn (OwnerHoldRecord $record): DateTimeImmutable => $record->placedAt, $this->standing(SharedHold::Drain));
        usort($placed, static fn (DateTimeImmutable $one, DateTimeImmutable $other): int => $one <=> $other);

        return array_first($placed);
    }

    // Read each time, never kept, because a worker's process outlives the owner's next command.
    #[Override]
    public function of(Account $account, UsageWindow $window): ?float
    {
        $latest = $this->entities->createQueryBuilder()
            ->select('override')
            ->from(CeilingOverrideRecord::class, 'override')
            ->where('override.provider = :provider')
            ->andWhere('override.account = :account')
            ->andWhere('override.window = :window')
            ->andWhere('override.until > :now')
            ->orderBy('override.position', 'DESC')
            ->setMaxResults(1)
            ->setParameter('provider', $account->provider)
            ->setParameter('account', $account->name)
            ->setParameter('window', $window)
            ->setParameter('now', $this->clock->now(), 'utc_datetime_immutable')
            ->getQuery()
            ->getOneOrNullResult();

        return $latest instanceof CeilingOverrideRecord ? $latest->percent : null;
    }

    /**
     * @return list<OwnerHoldRecord>
     */
    private function standing(SharedHold $hold): array
    {
        $now = $this->clock->now();
        $records = $this->entities->getRepository(OwnerHoldRecord::class)->findBy(['hold' => $hold, 'endedAt' => null]);

        return array_values(array_filter($records, static fn (OwnerHoldRecord $record): bool => $record->standsAt($now)));
    }

    private function place(SharedHold $hold, ?DateTimeImmutable $until): void
    {
        $this->entities->persist(new OwnerHoldRecord($hold, $this->clock->now(), $until));
        $this->entities->flush();
    }

    private function endAll(SharedHold $hold): void
    {
        $now = $this->clock->now();
        foreach ($this->standing($hold) as $record) {
            $record->end($now);
        }

        $this->entities->flush();
    }
}
