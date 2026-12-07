<?php

declare(strict_types=1);

namespace Intakt\Gates;

// The paragraph and page limits read a heading from the line's start as before the summary rule; the summary reads it from the content column of the item holding it.
enum MarkdownHeadingReading: string
{
    case Line = 'line';
    case ItemContent = 'item-content';
}
