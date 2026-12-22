<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

enum OwedRework: string
{
    case SentBack = 'sent-back';
    case MergeOfMain = 'merge-of-main';
}
