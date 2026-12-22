<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

final readonly class ConsumerState
{
    // Without the consumer's error output, because this goes into a failure text and a log line can name a message.
    public static function inWords(?ConsumerProcess $consumer): string
    {
        if (!$consumer instanceof ConsumerProcess) {
            return 'was never started';
        }

        $code = $consumer->exitCode();

        return null === $code ? 'is still running' : sprintf('exited with code %d', $code);
    }
}
