<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge\Infrastructure;

use Intakt\Plugin\LocalGitForge\Infrastructure\ChunkedRun;
use Intakt\Plugin\LocalGitForge\Infrastructure\SandboxStep;
use Intakt\Plugin\LocalGitForge\Infrastructure\WorkerDescriptors;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ChunkedRun::class)]
#[UsesClass(SandboxStep::class)]
#[UsesClass(WorkerDescriptors::class)]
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

    // Above the select limit every pipe is offered without a wait, so a step that writes 4 MiB at once is read at full speed and ends well within its limit; a pause before every read would take it past two seconds.
    public function testAStepThatWritesMuchAboveTheSelectLimitEndsWithinItsLimit(): void
    {
        $limits = posix_getrlimit();
        self::assertIsArray($limits);
        $soft = $this->limitOf($limits['soft openfiles']);
        $hard = $this->limitOf($limits['hard openfiles']);
        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_NOFILE, self::DESCRIPTORS + 100, $hard));
        $held = [];

        try {
            $held = $this->openedDescriptors(self::DESCRIPTORS);
            $bytes = 0;
            $exitCode = new ChunkedRun()->exitCodeOf(new SandboxStep([PHP_BINARY, '-r', 'echo str_repeat("a", 4 * 1024 * 1024);'], sys_get_temp_dir(), [], 2), static function (int $stream, string $chunk) use (&$bytes): void {
                $bytes += ChunkedRun::OUTPUT === $stream ? strlen($chunk) : 0;
            });

            self::assertSame(0, $exitCode);
            self::assertSame(4 * 1024 * 1024, $bytes);
        } finally {
            array_map(fclose(...), $held);
            posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
        }
    }

    // An open file and a listening socket of the worker reach the step only as the step's /dev/null, because isolation by mounts and network does not take away an open descriptor.
    public function testTheStepInheritsNoDescriptorOfTheWorker(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'chunked-run-held-');
        self::assertIsString($file);
        $held = fopen($file, 'r');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($held);
        self::assertIsResource($socket);

        try {
            $output = '';
            $exitCode = new ChunkedRun()->exitCodeOf(new SandboxStep([PHP_BINARY, '-r', 'foreach (scandir("/proc/self/fd") as $e) { if (ctype_digit($e)) { echo $e, " ", (string) @readlink("/proc/self/fd/".$e), "\n"; } }'], sys_get_temp_dir(), [], 10), static function (int $stream, string $chunk) use (&$output): void {
                $output .= ChunkedRun::OUTPUT === $stream ? $chunk : '';
            });

            self::assertSame(0, $exitCode);
            self::assertStringContainsString("0 /dev/null\n", $output);
            self::assertStringNotContainsString($file, $output);
            self::assertStringNotContainsString('socket:', $output);
        } finally {
            fclose($held);
            fclose($socket);
            unlink($file);
        }
    }

    // In a process of its own, because an open-files hard limit once lowered cannot be raised again. With the soft limit at the hard one there is no room to raise, so a worker using more than half of it must still start a step: the step closes the worker's descriptors itself instead of the worker opening one more for each.
    #[RunInSeparateProcess]
    public function testAWorkerUsingMoreThanHalfOfAnOpenFilesLimitItCannotRaiseStillStartsAStep(): void
    {
        self::assertTrue(posix_setrlimit(POSIX_RLIMIT_NOFILE, 64, 64), 'The open-files limit could not be set to 64, so the fixture cannot hold more than half of it.');
        $held = $this->openedDescriptors(40);

        try {
            $output = '';
            $exitCode = new ChunkedRun()->exitCodeOf(new SandboxStep([PHP_BINARY, '-r', 'echo "canary";'], sys_get_temp_dir(), [], 10), static function (int $stream, string $chunk) use (&$output): void {
                $output .= ChunkedRun::OUTPUT === $stream ? $chunk : '';
            });

            self::assertSame(0, $exitCode);
            self::assertSame('canary', $output);
        } finally {
            array_map(fclose(...), $held);
        }
    }

    // A listener that throws ends the read, so the step must not outlive it: it is killed at once, not left running past its limit.
    public function testAThrowingListenerEndsTheStep(): void
    {
        $marker = sys_get_temp_dir().'/chunked-run-'.bin2hex(random_bytes(6));

        try {
            new ChunkedRun()->exitCodeOf(new SandboxStep(['sh', '-c', 'echo first; sleep 2; touch "$1"', 'sh', $marker], sys_get_temp_dir(), [], 10), static function (): void {
                throw new RuntimeException('listener failed');
            });
            self::fail('The listener\'s failure did not reach the caller.');
        } catch (RuntimeException $failure) {
            self::assertSame('listener failed', $failure->getMessage());
        }

        sleep(3);
        self::assertFileDoesNotExist($marker);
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
