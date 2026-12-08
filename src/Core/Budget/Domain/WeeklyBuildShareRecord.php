<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\WeeklyShareOutOfRange;

// One row per build, never merged, because two builds that used the same share are two samples of the median.
#[ORM\Entity]
#[ORM\Table(name: 'budget_weekly_build_share')]
#[ORM\Index(name: 'budget_weekly_build_share_account', columns: ['provider', 'account'])]
final class WeeklyBuildShareRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column]
    public private(set) int $position;

    #[ORM\Column(length: 32, enumType: Provider::class)]
    public readonly Provider $provider;

    #[ORM\Column(length: 255)]
    public readonly string $account;

    #[ORM\Column]
    public readonly float $share;

    /**
     * @throws WeeklyShareOutOfRange
     */
    public function __construct(Account $account, float $share)
    {
        if (!is_finite($share) || $share < 0) {
            throw WeeklyShareOutOfRange::of($share);
        }

        $this->provider = $account->provider;
        $this->account = $account->name;
        // PostgreSQL and MySQL keep the sign of a negative zero that SQLite drops, so every engine stores the same zero.
        $this->share = $share + 0.0;
    }
}
