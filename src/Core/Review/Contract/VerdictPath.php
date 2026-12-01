<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Which path ended the Code reviewers' verdict step, so a reader can tell plain code from a model call.
enum VerdictPath: string
{
    case PlainCode = 'plain_code';
    case Model = 'model';
}
