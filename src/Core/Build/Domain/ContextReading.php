<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

enum ContextReading: string
{
    case Read = 'read';
    // Recorded instead of dropped, because a build whose figures were refused must not read like an older build that handed back none.
    case Malformed = 'malformed';
}
