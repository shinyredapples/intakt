<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Platform\Contract\CommandMessage;

// Names no catch-up, because which one goes first is decided only once the run holds the install's one place for it.
final readonly class RunCatchUp implements CommandMessage
{
}
