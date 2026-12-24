<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class AdvisoryAlert
{
    public function __construct(
        public string $project,
        public int $issue,
        public string $address,
        public DateTimeImmutable $since,
    ) {
    }

    public function isAbout(string $project, int $issue): bool
    {
        return $this->project === $project && $this->issue === $issue;
    }
}
