<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\RoundUsage;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Excluded from the container because LedgerRounds builds one per read.
#[Exclude]
final class LedgerUsageRows
{
    /** @var list<RecordedEvent|UsageStarted> */
    private array $rows = [];

    public function __construct(private readonly RoundPayloads $payloads)
    {
    }

    public function add(RecordedEvent $row): void
    {
        $this->rows[] = $row;
    }

    // Keep readable starts and drop failed ones because pricing would otherwise deserialize both again.
    /**
     * @param list<string> $rounds
     *
     * @return list<string>
     */
    public function callsOf(array $rounds): array
    {
        $tokens = new LedgerTokens();
        $kept = [];

        foreach ($this->rows as $row) {
            $read = $row instanceof UsageStarted ? $row : $this->payloads->readUsageStart($row);

            if (null === $read) {
                continue;
            }

            $kept[] = $read;

            if ($read instanceof UsageStarted) {
                $tokens->add($read);
            }
        }

        $this->rows = $kept;

        return $tokens->callsOf($rounds);
    }

    public function usage(): RoundUsage
    {
        return $this->payloads->usageIn($this->rows);
    }
}
