<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names no image, because a worker of a newer release must build that release's image and not the one the message was queued for.
final readonly class PrepareReviewProxy implements CommandMessage
{
}
