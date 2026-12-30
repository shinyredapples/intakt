<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A code reviewer's class of the protected part of a change, which counts only for the head it was given on: docs/design/05-architecture/07-reviews.md
enum ProtectedClass: string
{
    case Tightens = 'tightens';
    case Neutral = 'neutral';
    case Loosens = 'loosens';
}
