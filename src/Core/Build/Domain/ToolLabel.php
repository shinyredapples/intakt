<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

// The tools build.sh names in its context figures, the list its context filter holds; any other tool name is Other, because a name the builder chose must not leave the job.
enum ToolLabel: string
{
    case Agent = 'Agent';
    case Bash = 'Bash';
    case Edit = 'Edit';
    case Glob = 'Glob';
    case Grep = 'Grep';
    case MultiEdit = 'MultiEdit';
    case NotebookEdit = 'NotebookEdit';
    case Read = 'Read';
    case Skill = 'Skill';
    case Task = 'Task';
    case TodoWrite = 'TodoWrite';
    case ToolSearch = 'ToolSearch';
    case WebFetch = 'WebFetch';
    case WebSearch = 'WebSearch';
    case Write = 'Write';
    case Other = 'other';
}
