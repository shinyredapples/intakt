<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Reportable, so intakt:demo prints the message and fails instead of waiting minutes in silence for a rate-limited reviewer (issue #2802).
final class DemoProviderBusy extends RuntimeException implements ReportableFailure
{
    private const array LABS = [Provider::Anthropic, Provider::OpenAi];

    public static function for(string $waitedOn, Provider $provider, int $seconds): self
    {
        return new self(sprintf(
            'The %s cannot get an answer: %s is rate-limited for %d s and no fallback is free. Run intakt:demo again in a few minutes, or review with a key of another AI lab (%s, see "The demo with docker compose" in docs/reference/user-manual.md).',
            $waitedOn,
            $provider->value,
            $seconds,
            self::otherLabsThan($provider),
        ));
    }

    // Leaves out the rate-limited lab, because its own key is the one that waits.
    private static function otherLabsThan(Provider $provider): string
    {
        $others = array_filter(self::LABS, static fn (Provider $lab): bool => $lab !== $provider);

        return implode(' or ', array_map(static fn (Provider $lab): string => implode(', ', [...$lab->variables()]), $others));
    }
}
