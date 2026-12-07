<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\RunProbe;

use RuntimeException;

// Thrown before the commit's code runs, so a sandbox that cannot know what to hide is a broken probe path rather than a run without it.
final class ProbeSandboxRefused extends RuntimeException
{
}
