<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrideRefused;
use Intakt\Core\Budget\Contract\UsageWindow;

// Appended, never updated, so the newest row of an account and window is the owner's last word and an older longer one cannot come back at the newer one's expiry.
#[ORM\Entity]
#[ORM\Table(name: 'budget_ceiling_override')]
#[ORM\Index(name: 'budget_ceiling_override_scope', columns: ['provider', 'account', 'usage_window'])]
final class CeilingOverrideRecord
{
    public const int ACCOUNT_LENGTH = 255;

    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $position;

    #[ORM\Column(length: 32, enumType: Provider::class)]
    public readonly Provider $provider;

    #[ORM\Column(length: self::ACCOUNT_LENGTH)]
    public readonly string $account;

    /**
     * @throws CeilingOverrideRefused
     */
    public function __construct(
        Account $account,
        // Named usage_window because WINDOW is a reserved word of MySQL and PostgreSQL.
        #[ORM\Column(name: 'usage_window', length: 16, enumType: UsageWindow::class)]
        public readonly UsageWindow $window,
        #[ORM\Column]
        public readonly float $ceiling,
        #[ORM\Column(type: 'utc_datetime_immutable')]
        public readonly DateTimeImmutable $until,
    ) {
        // Refused here, because SQLite would store a longer name that MySQL and PostgreSQL refuse or cut.
        if (strlen($account->name) > self::ACCOUNT_LENGTH) {
            throw CeilingOverrideRefused::accountLength($account->name, self::ACCOUNT_LENGTH);
        }

        if (!is_finite($ceiling) || $ceiling < 1.0 || $ceiling > 100.0) {
            throw CeilingOverrideRefused::ceiling(var_export($ceiling, true));
        }

        $this->provider = $account->provider;
        $this->account = $account->name;
    }
}
