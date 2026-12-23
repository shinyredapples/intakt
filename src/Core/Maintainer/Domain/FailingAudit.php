<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\CommitId;

// Main pinned to one commit, so the CI failure, the audited files and the record speak about the same main.
final readonly class FailingAudit
{
    public function __construct(
        public string $project,
        public CommitId $main,
        public DateTimeImmutable $failedAt,
    ) {
    }
}
