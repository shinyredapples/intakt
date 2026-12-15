<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

enum CliCallLocation: string
{
    case InProcess = 'in process';
    case ReviewJob = 'review job';
    case Refused = 'refused: unsupported container engine';
}
