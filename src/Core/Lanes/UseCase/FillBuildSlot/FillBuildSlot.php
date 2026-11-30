<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Platform\Contract\CommandMessage;

// The slot goes to whichever project the weekly shares put first, so the project is not read. It stays a field because a removed field declares a drain (the message rules of docs/design/05-architecture/11-setup.md): a fill the previous release queued still decodes, and a fill this release queues still decodes after a rollback.
final readonly class FillBuildSlot implements CommandMessage
{
    public function __construct(
        public int $slot,
        public string $project = '',
    ) {
    }
}
