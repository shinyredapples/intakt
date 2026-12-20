<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

// One rule for every reader that tells Intakt's own comments, issues and labels from others', because GitHub alone sets the App an object was made through, and anyone can copy its text.
final class ThisApp
{
    /**
     * @param array<mixed> $object
     */
    public static function made(array $object, string $appId): bool
    {
        $app = $object['performed_via_github_app'] ?? null;
        $id = is_array($app) ? ($app['id'] ?? null) : null;

        return is_int($id) && (string) $id === $appId;
    }
}
