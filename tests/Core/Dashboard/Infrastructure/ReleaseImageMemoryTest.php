<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

// PHP's own memory_limit must sit above the worker ceiling, or a consumer dies mid-message before --memory-limit can stop it between messages (#5155).
#[CoversNothing]
final class ReleaseImageMemoryTest extends TestCase
{
    private const int MEGABYTE = 1024 * 1024;

    public function testTheImageInstallsAPhpMemoryLimitAboveTheWorkerCeiling(): void
    {
        $limit = $this->imageMemoryLimit();

        self::assertTrue($this->isAbove($limit, $this->ceilingMegabytes()), 'memory_limit '.$limit.' in the image is not above WORKER_MEMORY_CEILING_MB='.$this->ceilingMegabytes());
    }

    public function testALimitEqualToTheCeilingIsNotAbove(): void
    {
        self::assertFalse($this->isAbove('256M', 256));
    }

    public function testPhpsDefaultOf128mIsNotAboveTheImagesCeiling(): void
    {
        self::assertFalse($this->isAbove('128M', $this->ceilingMegabytes()));
    }

    public function testAnUnlimitedMemoryLimitIsAbove(): void
    {
        self::assertTrue($this->isAbove('-1', 256));
    }

    public function testTheConsumerFinishesItsMessageAndExitsCleanlyPastTheCeiling(): void
    {
        $limit = $this->imageMemoryLimit();
        $ceiling = $this->ceilingMegabytes();
        $limitBytes = ini_parse_quantity($limit);
        // Unlimited (-1) has no midpoint, because the limit is not a byte count, so hold a bounded amount past the ceiling.
        $between = -1 === $limitBytes ? ($ceiling + 32) * self::MEGABYTE : intdiv($limitBytes + $ceiling * self::MEGABYTE, 2);

        // display_errors on stderr, so a fatal error would show its "Allowed memory size" text instead of only exit code 255.
        $consumer = new Process(
            [PHP_BINARY, '-d', 'memory_limit='.$limit, '-d', 'display_errors=stderr', __DIR__.'/Fixtures/memory-ceiling-consumer.php', (string) $between, 'messenger:consume', 'memory', '--memory-limit='.$ceiling.'M'],
            timeout: 60,
        );
        $consumer->run();

        self::assertSame(0, $consumer->getExitCode(), $consumer->getOutput().$consumer->getErrorOutput());
        self::assertStringNotContainsString('Allowed memory size', $consumer->getOutput().$consumer->getErrorOutput());
        if (1 !== preg_match('/^handled a message holding (\d+) bytes$/m', $consumer->getOutput(), $held)) {
            self::fail('The consumer handled no message: '.$consumer->getOutput());
        }

        self::assertGreaterThan($ceiling * self::MEGABYTE, (int) $held[1]);
        if (-1 !== $limitBytes) {
            self::assertLessThan($limitBytes, (int) $held[1]);
        }
        self::assertStringContainsString("left in the queue: 1\n", $consumer->getOutput());
    }

    private function imageMemoryLimit(): string
    {
        if (1 !== preg_match('#^COPY (docker/\S+\.ini) /usr/local/etc/php/conf\.d/\S+\.ini$#m', $this->file('Dockerfile'), $copy)) {
            self::fail('The Dockerfile installs no ini into PHP\'s conf.d, so PHP\'s default memory_limit of 128M applies.');
        }

        $settings = parse_ini_file(dirname(__DIR__, 4).'/'.$copy[1]);
        if (!is_array($settings) || !is_string($settings['memory_limit'] ?? null)) {
            self::fail($copy[1].' sets no memory_limit.');
        }

        return $settings['memory_limit'];
    }

    private function ceilingMegabytes(): int
    {
        if (1 !== preg_match('/^\s+WORKER_MEMORY_CEILING_MB=(\d+)/m', $this->file('Dockerfile'), $ceiling)) {
            self::fail('The Dockerfile sets no WORKER_MEMORY_CEILING_MB.');
        }

        return (int) $ceiling[1];
    }

    private function isAbove(string $limit, int $ceilingMegabytes): bool
    {
        $bytes = ini_parse_quantity($limit);

        return -1 === $bytes || $bytes > $ceilingMegabytes * self::MEGABYTE;
    }

    private function file(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }
}
