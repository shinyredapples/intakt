<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

enum AuditState: string
{
    case Advisories = 'advisories';
    case NoAdvisories = 'no_advisories';
    case Unknown = 'unknown';
}
