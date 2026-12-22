<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
#[CoversClass(SecondProcess::class)]
final class SecondProcessTest extends TestCase
{
    private const int DEFAULT_WAIT_NANOSECONDS = 10_000_000_000;

    public function testAWaitWithItsOwnLimitEndsAtThatLimit(): void
    {
        $startedAt = hrtime(true);
        $process = SecondProcess::forked(static function (SecondProcess $process): string {
            $process->waitFor('never set', 0.05);

            return 'the mark came';
        });

        $outcome = $process->outcome();

        self::assertSame('RuntimeException: The mark "never set" never came.', $outcome);
        self::assertLessThan(self::DEFAULT_WAIT_NANOSECONDS, hrtime(true) - $startedAt);
    }
}
