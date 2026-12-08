<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;

// Carries nothing, because the drain standing is read anew on each poll.
final readonly class NoticeLongDrain implements CommandMessage
{
}
