<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because error output may hold a message or a configuration value, a withheld failure names only the exit code and a first error line of exactly Symfony's thrown-error heading (a PHP file base name and a line number).
enum ConsoleErrors: string
{
    case Repeated = 'repeated';
    case Withheld = 'withheld';
}
