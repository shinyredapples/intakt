<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Kept per head, because a code reviewer's class of the protected part says nothing of a later one: docs/design/05-architecture/07-reviews.md
enum ProtectedClass: string
{
    case Tightens = 'tightens';
    case Neutral = 'neutral';
    case Loosens = 'loosens';
}
