<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis;

use Symfony\Component\Process\Exception\ProcessStartFailedException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Looked up as the Claude Code and Codex bridges look their CLI up, on this process's PATH, then run once without a login, so a binary that is there but cannot start fails too.
final readonly class LocalClis
{
    private const float SECONDS = 10.0;

    public function runs(string $cli): bool
    {
        $binary = new ExecutableFinder()->find($cli);

        if (null === $binary) {
            return false;
        }

        $version = new Process([$binary, '--version'], sys_get_temp_dir(), timeout: self::SECONDS);

        try {
            $version->run();
        } catch (ProcessStartFailedException|ProcessTimedOutException) {
            return false;
        }

        return $version->isSuccessful();
    }
}
