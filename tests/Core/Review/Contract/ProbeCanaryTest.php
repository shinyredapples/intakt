<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\ProbeCanary;
use Intakt\Core\Review\Contract\ProbeFile;
use Intakt\Core\Review\Contract\ProbeOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProbeCanary::class)]
#[UsesClass(ProbeFile::class)]
#[UsesClass(ProbeOutcome::class)]
final class ProbeCanaryTest extends TestCase
{
    public function testACanaryThatPrintsItsLineAndEndsWithZeroPasses(): void
    {
        self::assertNull(ProbeCanary::failureOf(ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\nexit code: 0\n", 1.0)));
    }

    public function testACanaryThatEndsWithZeroAndPrintsItsLineWithWindowsLineEndingsPasses(): void
    {
        self::assertNull(ProbeCanary::failureOf(ProbeOutcome::ran(0, ProbeCanary::KNOWN_LINE."\r\nexit code: 0\r\n", 1.0)));
    }

    public function testACanaryThatEndsWithZeroWithoutItsLineFails(): void
    {
        self::assertSame('the canary probe ended with exit code 0 without its line: a bootstrap line', ProbeCanary::failureOf(ProbeOutcome::ran(0, "a bootstrap line\n", 1.0)));
    }

    public function testACanaryThatPrintsItsLineButEndsWithAnotherCodeFails(): void
    {
        self::assertNotNull(ProbeCanary::failureOf(ProbeOutcome::ran(1, ProbeCanary::KNOWN_LINE."\n", 1.0)));
    }

    public function testACanaryLineInsideAnotherLineDoesNotCount(): void
    {
        self::assertNotNull(ProbeCanary::failureOf(ProbeOutcome::ran(0, 'echo '.ProbeCanary::KNOWN_LINE."\n", 1.0)));
    }

    public function testACanaryThatDidNotRunFailsWithTheReasonOfThePath(): void
    {
        self::assertSame('bin/probe passed its time limit of 240 seconds.', ProbeCanary::failureOf(ProbeOutcome::timedOut('bin/probe passed its time limit of 240 seconds.', 240.0)));
    }

    public function testTheCanaryIsAProbeFileBinProbeAccepts(): void
    {
        self::assertSame('tests/Probe/IntaktProbeCanary.php', ProbeCanary::file()->path());
        self::assertStringContainsString(ProbeCanary::KNOWN_LINE, ProbeCanary::file()->content);
    }
}
