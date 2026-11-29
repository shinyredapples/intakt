<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Symfony\AI\Platform\Model;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// One model call as AccountFailoverPlatform sends it, kept together because a limit read from an answer sends the same call again to the next ranked account; excluded from the container because AccountFailoverPlatform builds one per call.
#[Exclude]
final readonly class AccountCall
{
    /**
     * @param non-empty-string|Model     $model
     * @param array<mixed>|string|object $input
     * @param array<string, mixed>       $options
     */
    public function __construct(
        public string|Model $model,
        public array|string|object $input,
        public array $options,
        public SendFailures $failures,
        public ?string $routerProvider,
    ) {
    }
}
