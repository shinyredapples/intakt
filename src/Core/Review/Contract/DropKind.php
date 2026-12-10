<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Which check of plain code dropped a finding, because only a finding the checkout refutes may leave a changes vote without anything to act on.
enum DropKind: string
{
    case Quote = 'quote';
    case DeclaredName = 'declared_name';
}
