<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

enum FixableBy: string
{
    case Developer = 'developer';
    case Owner = 'owner';

    // An alias, not a case: the stored and published value is already "developer", and #4017 renames the code identifiers that still say Builder.
    public const self Builder = self::Developer;
}
