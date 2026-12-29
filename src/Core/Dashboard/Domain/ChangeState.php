<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Closure;
use Intakt\Core\Review\Contract\ReviewStatus;

// Closed covers a merge too, because the watcher forgets a merged pull request the way it forgets a closed one.
enum ChangeState: string
{
    case Open = 'open';
    case Closed = 'closed';

    // None for a closed pull request, because Review::column() places its card without the status, and one lookup per closed change was most of placing a busy board (#5426).
    /**
     * @param Closure(): ?ReviewStatus $lookedUp
     */
    public function statusOfACard(Closure $lookedUp): ?ReviewStatus
    {
        return match ($this) {
            self::Open => $lookedUp(),
            self::Closed => null,
        };
    }
}
