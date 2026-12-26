<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

enum Substitution: string
{
    case Allowed = 'allowed';
    case NotYet = 'not_yet';
}
