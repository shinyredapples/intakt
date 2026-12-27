<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

// Where an approved head that needs the owner stands, because only one publication of the head carries the request: docs/design/05-architecture/08-merge.md
enum OwnerAskStep: string
{
    case Deferred = 'deferred';
    case Asking = 'asking';
    case Asked = 'asked';
    case Answered = 'answered';
}
