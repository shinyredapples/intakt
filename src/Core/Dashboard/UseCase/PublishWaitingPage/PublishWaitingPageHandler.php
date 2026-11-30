<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\PublishWaitingPage;

use Intakt\Core\Dashboard\Infrastructure\LiveWaitingPage;
use Intakt\Core\Platform\Contract\AsCommandHandler;

#[AsCommandHandler]
final readonly class PublishWaitingPageHandler
{
    public function __construct(private LiveWaitingPage $page)
    {
    }

    public function __invoke(PublishWaitingPage $command): void
    {
        $this->page->publishTheWaitingPage();
    }
}
