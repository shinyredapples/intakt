<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

enum SearchTargetKind: string
{
    case Name = 'name';
    case File = 'file';
    case Test = 'test';
}
