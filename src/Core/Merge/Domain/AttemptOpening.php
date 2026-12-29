<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Three answers and not two, because a new turn on an open attempt starts no new push to record but still needs a job of its own to read main back.
enum AttemptOpening
{
    case Started;
    case JoinedByANewTurn;
    case Known;
}
