<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

// The programs build.sh names for a Bash call in its context figures, the list its context filter holds; any other command is Other, because its arguments and paths must not leave the job.
enum CommandShape: string
{
    case Check = 'bin/check';
    case Console = 'bin/console';
    case PhpUnit = 'vendor/bin/phpunit';
    case PhpStan = 'vendor/bin/phpstan';
    case PhpCsFixer = 'vendor/bin/php-cs-fixer';
    case Rector = 'vendor/bin/rector';
    case Git = 'git';
    case GitAdd = 'git-add';
    case GitCommit = 'git-commit';
    case GitDiff = 'git-diff';
    case GitGrep = 'git-grep';
    case GitLog = 'git-log';
    case GitShow = 'git-show';
    case GitStatus = 'git-status';
    case Cat = 'cat';
    case Composer = 'composer';
    case Find = 'find';
    case Grep = 'grep';
    case Head = 'head';
    case LoopPrecheck = 'loop-precheck';
    case Ls = 'ls';
    case Php = 'php';
    case Rg = 'rg';
    case Sed = 'sed';
    case Tail = 'tail';
    case Wc = 'wc';
    case Other = 'other';
}
