<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\UsageWindow;

#[ORM\Entity]
#[ORM\Table(name: 'budget_ceiling_override')]
#[ORM\Index(name: 'budget_ceiling_override_account', columns: ['provider', 'account'])]
final class CeilingOverrideRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $position;

    #[ORM\Column(length: 32, enumType: Provider::class)]
    public readonly Provider $provider;

    #[ORM\Column(length: 255)]
    public readonly string $account;

    public function __construct(
        Account $account,
        #[ORM\Column(name: 'usage_window', length: 16, enumType: UsageWindow::class)]
        public readonly UsageWindow $window,
        #[ORM\Column(type: 'float')]
        public readonly float $percent,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $until,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $placedAt,
        // The position of the last shared hold written before this override, because a timestamp of whole seconds cannot order a back-off placed in the same second.
        #[ORM\Column(name: 'lifts_through', nullable: true)]
        public readonly ?int $liftsThrough = null,
    ) {
        $this->provider = $account->provider;
        $this->account = $account->name;
    }
}
