<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because a gate whose findings must repeat nothing the change's code wrote names each failed listing by its exit code and at most Symfony's heading of where an error was thrown.
enum ConsoleErrors: string
{
    case Repeated = 'repeated';
    case Withheld = 'withheld';
}
