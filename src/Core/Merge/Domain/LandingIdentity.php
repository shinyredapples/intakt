<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Domain;

// Recorded with every attempt, because main's watchdog accepts a landing only from the identity that announced it (docs/design/05-architecture/08-merge.md, watching main); the Maintainer's identity moves no ref yet.
enum LandingIdentity: string
{
    case App = 'app';
}
