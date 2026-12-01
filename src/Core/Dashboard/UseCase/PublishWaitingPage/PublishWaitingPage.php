<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\PublishWaitingPage;

use Intakt\Core\Platform\Contract\CommandMessage;

// Carries nothing, because the worker that handles it reads the page as it is then.
final readonly class PublishWaitingPage implements CommandMessage
{
}
