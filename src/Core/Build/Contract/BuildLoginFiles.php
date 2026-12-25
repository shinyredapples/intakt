<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// The name a build's login files start with in the prompt folder, because a review's sweep of that folder removes one a killed worker left too.
final readonly class BuildLoginFiles
{
    public const string PREFIX = 'build-login-';
}
