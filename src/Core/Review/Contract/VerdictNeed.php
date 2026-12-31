<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// What only a verdict can show, so the owner is asked when it arrives: docs/design/05-architecture/08-merge.md
enum VerdictNeed: string
{
    case LooseningClass = 'loosening_class';
    case MissingClass = 'missing_class';
    case SecurityDisagreement = 'security_disagreement';
}
