<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because the paragraph and page limits may never measure less than before the summary rule, only the summary reads a fence inside a comment block as hidden.
enum MarkdownCommentReading: string
{
    case Hidden = 'hidden';
    case Ignored = 'ignored';
}
