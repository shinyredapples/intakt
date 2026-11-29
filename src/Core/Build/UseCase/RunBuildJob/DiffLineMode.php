<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

enum DiffLineMode: string
{
    case Starting = 'starting';
    case Header = 'header';
    case Pending = 'pending';
    case Hashing = 'hashing';
}
