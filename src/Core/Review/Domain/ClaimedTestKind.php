<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

// The kind of test a finding's words name, backed by the noun itself, so a declaration of the other kind cannot refute the claim.
enum ClaimedTestKind: string
{
    case Either = '';
    case TestClass = 'test class';
    case TestMethod = 'test method';
}
