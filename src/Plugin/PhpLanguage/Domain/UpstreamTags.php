<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

// A port, because the answer comes from the network, which no test may reach.
interface UpstreamTags
{
    // Unread when the answer takes longer than the seconds given, because the caller spends one limit on several tags.
    /**
     * @throws UpstreamTagNotRead
     */
    public function commitOf(string $repositoryUrl, string $tag, float $seconds): ?string;
}
