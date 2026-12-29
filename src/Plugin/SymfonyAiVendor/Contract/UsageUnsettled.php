<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Contract;

use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;

final readonly class UsageUnsettled
{
    /**
     * @param list<TokenUsageRow> $usages
     */
    public function __construct(
        public string $call,
        public string $phase,
        public string $failure,
        public array $usages,
        // The key-safe reason of a container engine's failure; left out when null, so any other failure reads like a row written before it was recorded.
        #[Context(normalizationContext: [AbstractObjectNormalizer::SKIP_NULL_VALUES => true])]
        public ?string $reason = null,
    ) {
    }
}
