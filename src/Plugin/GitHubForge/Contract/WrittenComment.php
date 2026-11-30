<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Who wrote it and through which App, because another App posting with a writer's token keeps that writer's login, and only the person's own comment or one by this App may be trusted.
#[Exclude]
final readonly class WrittenComment
{
    public function __construct(
        public string $author,
        public bool $byPerson,
        public bool $byThisApp,
        public string $body,
    ) {
    }
}
