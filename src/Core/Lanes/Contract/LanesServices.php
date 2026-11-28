<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// The container ids and parameter names of this module, so config and code never spell one twice.
final readonly class LanesServices
{
    public const string BUILD_SLOT_MACHINE = 'build_slot';

    public const string CLONES_DIRECTORY = 'intakt.lanes.clones_directory';
}
