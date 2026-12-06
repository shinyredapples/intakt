<?php

declare(strict_types=1);

namespace Intakt\Gates;

enum DocsRatchetLayout: string
{
    case Legacy = 'legacy';
    case Split = 'split';
}
