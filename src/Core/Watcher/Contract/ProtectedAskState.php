<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

enum ProtectedAskState: string
{
    case Open = 'open';
    case Approved = 'approved';
    case SentBack = 'sent_back';
}
