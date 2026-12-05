<?php

declare(strict_types=1);

namespace Intakt\Plugin\Vendor\Contract;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class ProviderRateLimited extends RuntimeException
{
    private const int MAX_RETRY_AFTER_SECONDS = 86400;

    public readonly ?int $retryAfterSeconds;

    public function __construct(?int $retryAfterSeconds, Throwable $previous)
    {
        parent::__construct('The provider limited the call (rate limit or quota).', previous: $previous);

        // Clamped so that a negative wait never puts the reset in the past and a huge one never puts it out of reach.
        $this->retryAfterSeconds = null === $retryAfterSeconds ? null : min(self::MAX_RETRY_AFTER_SECONDS, max(0, $retryAfterSeconds));
    }

    // The account vendor waits out a transient failure like a limit, so a caller that acts only on a provider's limit can tell the two apart.
    public function followsATransientFailure(): bool
    {
        return $this->getPrevious() instanceof ProviderFailedTransiently;
    }

    // Null when the provider sent no reset, so a caller never invents one.
    public function resetsAt(DateTimeImmutable $now): ?DateTimeImmutable
    {
        return null === $this->retryAfterSeconds ? null : $now->modify(sprintf('+%d seconds', $this->retryAfterSeconds));
    }
}
