<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Why plain code took a finding away from the verdict step, because only a finding the head's own declaration refutes may set its reviewer's vote aside; a quote drop never does.
enum DropKind: string
{
    case Quote = 'quote';
    case DeclaredName = 'declared_name';
}
