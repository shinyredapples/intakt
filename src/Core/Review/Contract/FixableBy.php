<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

enum FixableBy: string
{
    case Developer = 'developer';
    case Owner = 'owner';

    // A constant rather than a case because the schema is built from the cases and must not offer builder; kept until #4017 renames the code identifiers.
    public const self Builder = self::Developer;
}
