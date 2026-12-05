<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Git\UseCase\PushBranch;

use Intakt\Core\HandBack\Contract\CheckResults;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Override;

// In memory, because a push test needs to see which head a result is carried to and no database.
final class RememberedCheckResults implements CheckResults
{
    /** @var array<string, HeadCheckResult> */
    private array $byHead = [];

    public function record(string $head, HeadCheckResult $result): void
    {
        $this->byHead[$head] = $result;
    }

    #[Override]
    public function ofHead(string $head): ?HeadCheckResult
    {
        return $this->byHead[$head] ?? null;
    }

    #[Override]
    public function carryToSigned(string $checked, string $signed): void
    {
        if (isset($this->byHead[$checked]) && !isset($this->byHead[$signed])) {
            $this->byHead[$signed] = $this->byHead[$checked];
        }
    }
}
