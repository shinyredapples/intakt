<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

enum InlinePartKind: string
{
    case Escape = 'escape';
    case Backticks = 'backticks';
    case Comment = 'comment';
    case Autolink = 'autolink';
    case Tag = 'tag';
    case Address = 'address';
    case Shorthand = 'shorthand';
    case Bracket = 'bracket';
}
