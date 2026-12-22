<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

enum UnknownCause: string
{
    case FilesUnreadable = 'files_unreadable';
    case ComposerNotRun = 'composer_not_run';
    case TimedOut = 'timed_out';
    case RepositoryUnreachable = 'repository_unreachable';
    case NoValidReport = 'no_valid_report';
}
