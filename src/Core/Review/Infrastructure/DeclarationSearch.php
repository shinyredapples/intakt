<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

// Declared is the only answer that proves a name exists; Uncertain keeps the claim open, because a declaration that may not run, a doubled name or an unreadable file proves nothing.
enum DeclarationSearch: string
{
    case Declared = 'declared';
    case NotFound = 'not_found';
    case Uncertain = 'uncertain';
}
