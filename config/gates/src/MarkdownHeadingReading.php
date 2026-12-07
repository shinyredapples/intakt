<?php

declare(strict_types=1);

namespace Intakt\Gates;

// Because the paragraph and page limits may never measure less than before the summary rule, they read a heading from the line's start; the summary reads it from the item's content column.
enum MarkdownHeadingReading: string
{
    case Line = 'line';
    case ItemContent = 'item-content';
}
