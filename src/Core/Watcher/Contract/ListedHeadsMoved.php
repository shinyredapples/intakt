<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// Dispatched after a listing recorded a new head or a close, because a moved head alone can end a wait a view shows (an owner's open findings wait on the head they were found on) while the watcher writes no line for it, for example a green head waiting for lane capacity.
final readonly class ListedHeadsMoved
{
    public function __construct(public string $project)
    {
    }
}
