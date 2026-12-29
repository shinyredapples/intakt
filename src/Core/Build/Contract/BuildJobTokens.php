<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// One reading of a build_job row's usage, because the allowance of a running task and a report over merged ones must count the same tokens.
final readonly class BuildJobTokens
{
    // Null for a usage that was missing or not read, because the job's tokens are unknown then, not zero.
    public static function in(RecordedEvent $job): ?int
    {
        $usage = PayloadFields::of($job)->within('usage');

        if (UsageReading::Read->value !== $usage->text('reading')) {
            return null;
        }

        return BuildUsage::fromCounts(array_combine(BuildUsage::COUNTS, array_map($usage->number(...), BuildUsage::COUNTS)))?->total();
    }
}
