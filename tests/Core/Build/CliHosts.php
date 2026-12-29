<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

// The hosts config/packages/ai.php sets, for tests that build RunBuildJob by hand, because a tier's host is looked up before the job starts.
final readonly class CliHosts
{
    public const array ALL = ['claude_code' => 'api.anthropic.com', 'codex' => 'chatgpt.com'];
}
