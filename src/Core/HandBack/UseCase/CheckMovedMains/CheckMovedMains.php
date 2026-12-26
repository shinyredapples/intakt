<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Platform\Contract\CommandMessage;

// All projects in one message, because they are checked one after another, and a message each would let a project whose main always moves keep the others waiting.
final readonly class CheckMovedMains implements CommandMessage
{
}
