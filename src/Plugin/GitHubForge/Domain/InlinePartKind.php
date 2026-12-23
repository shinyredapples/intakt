<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

enum InlinePartKind: string
{
    case Escape = 'escape';
    case Backticks = 'backticks';
    case Comment = 'comment';
    // Apart from a comment, because GitHub reads it as text, where it opts in to nothing.
    case CommentInTarget = 'comment_in_target';
    case Autolink = 'autolink';
    case Tag = 'tag';
    case Address = 'address';
    case Shorthand = 'shorthand';
    case Bracket = 'bracket';
}
