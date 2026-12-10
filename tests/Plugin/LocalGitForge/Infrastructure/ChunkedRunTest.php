<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\Infrastructure;

use Intakt\Plugin\LocalGitForge\Infrastructure\ChunkedRun;
use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxStep;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChunkedRun::class)]
#[UsesClass(SandboxStep::class)]
final class ChunkedRunTest extends TestCase
{
    private const int DESCRIPTORS = 1100;

    // stream_select() fails for good once a pipe's descriptor is at or above FD_SETSIZE (1024), so a step that ends at once must still give its output and exit code instead of timing out.
    public function testAStepWhosePipesAreAboveTheSelectLimitStillGivesItsOutputAndExitCode(): void
    {
        $limits = posix_getrlimit();
        self::assertIsArray($limits);
        $soft = $this->limitOf($limits['soft openfiles']);
        $hard = $this->limitOf($limits['hard openfiles']);
        self::assertTrue(POSIX_RLIMIT_INFINITY === $hard || $hard >= self::DESCRIPTORS + 100, sprintf('The hard open-files limit %d is below %d, so the descriptors cannot pass FD_SETSIZE.', $hard, self::DESCRIPTORS + 100));
        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_NOFILE, self::DESCRIPTORS + 100, $hard));
        $held = [];

        try {
            $held = $this->openedDescriptors(self::DESCRIPTORS);
            $output = '';
            $started = hrtime(true);
            $exitCode = new ChunkedRun()->exitCodeOf(new SandboxStep([PHP_BINARY, '-r', 'echo "canary";'], sys_get_temp_dir(), [], 2), static function (int $stream, string $chunk) use (&$output): void {
                $output .= ChunkedRun::OUTPUT === $stream ? $chunk : '';
            });

            self::assertSame(0, $exitCode);
            self::assertSame('canary', $output);
            self::assertLessThan(1_500_000_000, hrtime(true) - $started);
        } finally {
            array_map(fclose(...), $held);
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        }
    }

    private function limitOf(int|string $limit): int
    {
        return 'unlimited' === $limit ? POSIX_RLIMIT_INFINITY : (int) $limit;
    }

    /**
     * @return list<resource>
     */
    private function openedDescriptors(int $count): array
    {
        $held = [];

        while (count($held) < $count) {
            $stream = fopen('/dev/null', 'r');
            self::assertIsResource($stream);
            $held[] = $stream;
        }

        return $held;
    }
}
