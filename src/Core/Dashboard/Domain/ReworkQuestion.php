<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

// Apart from the status, because only an open rework question on the listed head holds whatever a running round decides, while an owner ask read after the ledger can belong to that round's publication.
enum ReworkQuestion: string
{
    case Open = 'open';
    case None = 'none';
}
