<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because a gate whose findings must repeat nothing the change's code wrote names each failed listing by its exit code alone.
enum ConsoleErrors: string
{
    case Repeated = 'repeated';
    case Withheld = 'withheld';
}
