<?php

declare(strict_types=1);

namespace Intakt\Gates;

enum MarkdownHtmlKind: string
{
    case None = 'none';
    case Comment = 'comment';
    case Element = 'element';
}
