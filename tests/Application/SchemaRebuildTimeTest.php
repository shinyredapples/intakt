<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Process\Process;

#[CoversClass(SchemaRebuildTime::class)]
final class SchemaRebuildTimeTest extends TestCase
{
    private string $file;

    public function testTheReportAddsUpTheTimeOfEveryRebuild(): void
    {
        $clock = new MockClock();
        $time = new SchemaRebuildTime($this->file);

        $time->measure(static fn () => $clock->sleep(1.5), $clock);
        $time->measure(static fn () => $clock->sleep(0.25), $clock);

        self::assertSame('Schema rebuild time in EmptyDatabase::rowsIn(): 1.750 s over 2 rebuilds.'.PHP_EOL, $this->reportOf($time));
    }

    public function testARebuildThatFailsIsStillCounted(): void
    {
        $clock = new MockClock();
        $time = new SchemaRebuildTime($this->file);

        try {
            $time->measure(static function () use ($clock): void {
                $clock->sleep(2.0);

                throw new RuntimeException('The schema could not be created.');
            }, $clock);
        } catch (RuntimeException) {
        }

        self::assertSame('Schema rebuild time in EmptyDatabase::rowsIn(): 2.000 s over 1 rebuilds.'.PHP_EOL, $this->reportOf($time));
    }

    public function testARunReportsItsTotalOnlyOnce(): void
    {
        $clock = new MockClock();
        $time = new SchemaRebuildTime($this->file);
        $time->measure(static fn () => $clock->sleep(1.0), $clock);
        $this->reportOf($time);

        self::assertSame('', $this->reportOf($time));
    }

    public function testAnUnreadableTimeFileIsReportedWithoutFailing(): void
    {
        chmod($this->file, 0o000);
        if (is_readable($this->file)) {
            self::markTestSkipped('This process can read a file whatever its permissions.');
        }

        self::assertSame(sprintf('Schema rebuild time could not be read from %s.%s', $this->file, PHP_EOL), $this->reportOf(new SchemaRebuildTime($this->file)));
    }

    public function testARebuildIsKeptWhenItsTimeCannotBeRecorded(): void
    {
        $clock = new MockClock();
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $file = $this->file.'-missing/time';
        $rebuilt = false;

        new SchemaRebuildTime($file, $stream)->measure(static function () use (&$rebuilt): void {
            $rebuilt = true;
        }, $clock);

        self::assertTrue($rebuilt);
        self::assertSame(sprintf('Schema rebuild time could not be recorded in %s.%s', $file, PHP_EOL), stream_get_contents($stream, offset: 0));
    }

    public function testARebuildThatFailsKeepsItsFailureWhenItsTimeCannotBeRecorded(): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        try {
            new SchemaRebuildTime($this->file.'-missing/time', $stream)->measure(static function (): never {
                throw new RuntimeException('The schema could not be created.');
            }, new MockClock());
            self::fail('The rebuild failure was swallowed.');
        } catch (RuntimeException $failure) {
            self::assertSame('The schema could not be created.', $failure->getMessage());
        }
    }

    public function testARunStartedBeforeAnIsolatedFirstRebuildStillReportsOnceAfterItsSummary(): void
    {
        $run = new Process([PHP_BINARY, __DIR__.'/Fixtures/isolated-first-rebuild.php'], env: [SchemaRebuildTime::FILE_VARIABLE => false]);
        $run->run();

        self::assertSame(0, $run->getExitCode());
        self::assertSame('Tests: 2, Assertions: 2, Failures: 0.'.PHP_EOL, $run->getOutput());
        self::assertSame('Schema rebuild time in EmptyDatabase::rowsIn(): 0.500 s over 2 rebuilds.'.PHP_EOL, $run->getErrorOutput());
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function testAnEngineRunPrintsOneReportAfterItsSummaryAndKeepsItsExitStatus(int $status): void
    {
        $run = $this->engineRun($status);

        self::assertSame($status, $run->getExitCode());
        self::assertSame(sprintf('Tests: 2, Assertions: 2, Failures: %d.%s', $status, PHP_EOL), $run->getOutput());
        self::assertSame('Schema rebuild time in EmptyDatabase::rowsIn(): 0.500 s over 2 rebuilds.'.PHP_EOL, $run->getErrorOutput());
    }

    public function testEachEngineRunReportsItsOwnTotal(): void
    {
        $first = $this->engineRun(0);
        $second = $this->engineRun(0);

        self::assertSame($first->getErrorOutput(), $second->getErrorOutput());
        self::assertSame(1, substr_count($second->getErrorOutput(), 'Schema rebuild time'));
    }

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'intakt-schema-rebuild-test-');
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            chmod($this->file, 0o600);
            unlink($this->file);
        }
    }

    private function reportOf(SchemaRebuildTime $time): string
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        $time->report($stream);

        return (string) stream_get_contents($stream, offset: 0);
    }

    private function engineRun(int $status): Process
    {
        $run = new Process([PHP_BINARY, __DIR__.'/Fixtures/server-engine-run.php'], env: [SchemaRebuildTime::FILE_VARIABLE => false, 'ENGINE_EXIT_STATUS' => (string) $status]);
        $run->run();

        return $run;
    }
}
