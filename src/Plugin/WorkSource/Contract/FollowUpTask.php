<?php

declare(strict_types=1);

namespace Intakt\Plugin\WorkSource\Contract;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The key names the outcome the task follows up and never the delivery that files it, because it alone keeps a repeated delivery from filing a second task; the moment is that outcome's, so a search for an earlier filing need not look further back.
#[Exclude]
final readonly class FollowUpTask
{
    public function __construct(
        public string $title,
        public string $body,
        public string $key,
        public DateTimeImmutable $since,
    ) {
    }
}
