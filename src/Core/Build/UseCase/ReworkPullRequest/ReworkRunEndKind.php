<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\ReworkPullRequest;

enum ReworkRunEndKind: string
{
    case Stopped = 'stopped';
    case NothingToAssemble = 'nothing_to_assemble';
    case Built = 'built';
}
