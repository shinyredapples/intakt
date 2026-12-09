<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// The risks a split vote never approves past (docs/design/05-architecture/07-reviews.md, review convergence), named by the reviewer as data rather than words in the text, so plain code reads them.
enum FindingTag: string
{
    case Security = 'security';
    case DataLoss = 'data loss';
    case Concurrency = 'concurrency';
}
