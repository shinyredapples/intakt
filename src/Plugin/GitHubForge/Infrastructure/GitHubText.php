<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// One home for the CI reads' required text, so the failed-job listing and the run's provenance refuse a missing field alike.
final class GitHubText
{
    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    public static function in(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }
}
