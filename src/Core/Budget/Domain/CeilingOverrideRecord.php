<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\UsageWindow;

// Placements are appended, never updated, so a newer override that expires first leaves the older one in force until its own expiry.
#[ORM\Entity]
#[ORM\Table(name: 'budget_ceiling_override')]
#[ORM\Index(name: 'budget_ceiling_override_window', columns: ['provider', 'account', 'usage_window'])]
final class CeilingOverrideRecord
{
    public const int ACCOUNT_LENGTH = 255;

    // Of two placements in one second the higher position is the newer one, because the database counts rows in the order they were stored.
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $position;

    #[ORM\Column(length: 32, enumType: Provider::class)]
    public readonly Provider $provider;

    #[ORM\Column(length: self::ACCOUNT_LENGTH)]
    public readonly string $account;

    /**
     * @throws CeilingOverrideAccountTooLong
     */
    public function __construct(
        Account $account,
        #[ORM\Column(length: 16, enumType: UsageWindow::class)]
        public readonly UsageWindow $usageWindow,
        #[ORM\Column]
        public readonly float $ceiling,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $until,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $placedAt,
    ) {
        if (strlen($account->name) > self::ACCOUNT_LENGTH) {
            throw CeilingOverrideAccountTooLong::over(self::ACCOUNT_LENGTH);
        }

        $this->provider = $account->provider;
        $this->account = $account->name;
    }
}
