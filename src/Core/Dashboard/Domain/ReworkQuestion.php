<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Where a running round's owner wait comes from: only an open rework question on the listed head holds whatever that round decides.
enum ReworkQuestion: string
{
    case Open = 'open';
    case None = 'none';
}
