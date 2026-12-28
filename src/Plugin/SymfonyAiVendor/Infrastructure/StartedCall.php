<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\Tier;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The tier a call ran on with the account it may not go to, because the wait after its failure must be read over the same accounts as the call.
#[Exclude]
final readonly class StartedCall
{
    public function __construct(
        public string $project,
        public Tier $tier,
        // An account key (AccountChoice), so null means the call may go to any account.
        public ?string $except = null,
    ) {
    }
}
