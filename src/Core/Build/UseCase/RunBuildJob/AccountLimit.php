<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The limit a job's account stood at when the job ended, from the vendor's own answer, with what the session had said until then.
#[Exclude]
final readonly class AccountLimit
{
    public function __construct(
        public ?DateTimeImmutable $resetsAt,
        // The builder's own words, so it reaches a prompt only through a fence.
        public string $conversation,
    ) {
    }
}
