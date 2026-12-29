<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

// The name an earlier release's build login files start with in the prompt folder, kept because a review's sweep of that folder still removes one a killed worker left; a build job is mounted no login any more.
final readonly class BuildLoginFiles
{
    public const string PREFIX = 'build-login-';
}
