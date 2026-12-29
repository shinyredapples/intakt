<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

enum MarkdownLine
{
    case Blank;
    case Code;
    case Html;
    case Paragraph;
    case Row;
    case Alone;
}
