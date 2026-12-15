<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

// Dispatched after a listing that moved a pull request to another commit committed, because a replacement head can end a wait (an owner's) without the watcher writing a state line, and a view that reads the listed heads must still update.
final readonly class ListedHeadsChanged
{
}
