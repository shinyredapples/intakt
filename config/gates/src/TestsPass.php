<?php

declare(strict_types=1);

namespace Intakt\Gates;

// The two PHPUnit configurations of the tests gate, named as its workers name them.
enum TestsPass: string
{
    case Sqlite = 'sqlite';
    case Gates = 'gates';

    public function configuration(): string
    {
        return match ($this) {
            self::Sqlite => 'phpunit.dist.xml',
            self::Gates => 'phpunit.gates.xml',
        };
    }
}
