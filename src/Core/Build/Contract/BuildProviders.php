<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Ai\Contract\Provider;

// The vendors whose CLI a build job runs, in one place, because the model choice, the job and the team page must agree.
final readonly class BuildProviders
{
    public const array ALL = [Provider::ClaudeCode, Provider::Codex];
}
