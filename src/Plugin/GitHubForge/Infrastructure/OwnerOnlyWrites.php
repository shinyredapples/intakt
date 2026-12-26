<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Domain\OwnerDecision;
use SensitiveParameter;

// Only the owner's own account approves a head or sends it back, so a text a model wrote must not reach GitHub as either under Intakt's name.
final class OwnerOnlyWrites
{
    // From the repository's own path on, because a repository can itself be named `reviews` or `comments`.
    private const string DISCUSSION = '#/repos/[^/]+/[^/]+/(?:issues|pulls)/(?:\d+/)?(comments|reviews)(?:[/?]|\z)#';

    /**
     * @param array<string, mixed> $options
     *
     * @throws ForgeWriteFailed
     */
    public static function refuseRequest(string $method, string $url, #[SensitiveParameter] array $options): void
    {
        if ('GET' === $method || 1 !== preg_match(self::DISCUSSION, $url, $written)) {
            return;
        }

        $payload = is_array($options['json'] ?? null) ? $options['json'] : [];
        // Anything but a comment, a missing event too, because GitHub keeps such a review pending and a later call can submit it as an approval.
        if ('reviews' === $written[1] && 'COMMENT' !== ($payload['event'] ?? null)) {
            throw new ForgeWriteFailed('Intakt posts a review on GitHub only as a comment, never as an approval or a request for changes, so it is not sent.');
        }

        self::refuseTexts(is_string($payload['body'] ?? null) ? $payload['body'] : '');
    }

    /**
     * @throws ForgeWriteFailed
     */
    public static function refuseTexts(string ...$texts): void
    {
        if (array_any($texts, OwnerDecision::isWrittenIn(...))) {
            throw new ForgeWriteFailed('The text is an owner\'s decision on a head (approve or changes with its commit id), which only the owner\'s own account writes, so Intakt does not post it.');
        }
    }
}
