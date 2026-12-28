<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Psr\Log\LoggerInterface;
use Throwable;

// A full disk can fail the logger as well as a store, and a build that ran must lose its outcome to neither.
final readonly class BuildErrorLog
{
    public function __construct(
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param array<string, string> $names
     */
    public function report(string $message, array $names, Throwable $failure): void
    {
        try {
            $this->logger->error($message, [...$names, 'exception' => $failure]);
            // Boundary: the build's outcome, which a logger that cannot write must not replace.
        } catch (Throwable $unlogged) {
            foreach ($names as $placeholder => $name) {
                $message = str_replace('{'.$placeholder.'}', $name, $message);
            }

            // By class only, because the logger's message can carry text it would have redacted.
            error_log(sprintf("Build's logger failed (%s) while reporting: %s", get_debug_type($unlogged), $message));
        }
    }
}
