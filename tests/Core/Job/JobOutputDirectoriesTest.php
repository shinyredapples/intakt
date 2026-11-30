<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use ErrorException;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobOutputRefused;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

// The watch of a running job reads its output while the job can still change it, so each file is checked on the handle the reader opened, not only by its path.
#[CoversClass(JobOutputDirectories::class)]
#[UsesClass(JobOutput::class)]
#[UsesClass(JobOutputFile::class)]
#[UsesClass(JobOutputRefused::class)]
final class JobOutputDirectoriesTest extends TestCase
{
    public function testAFileTheJobLeavesAsItWasCheckedIsRead(): void
    {
        $output = $this->whenTheOutputIsRead('plain');

        self::assertSame('xxxx', $output->contents('usage.log'));
    }

    public function testAFileTheJobReplacesWithALinkAfterItsCheckIsRefusedUnread(): void
    {
        $this->expectExceptionObject(JobOutputRefused::notAPlainFile('usage.log'));

        $this->whenTheOutputIsRead('link');
    }

    public function testAFileTheJobReplacesWithANamedPipeAfterItsCheckIsRefusedUnread(): void
    {
        $this->expectExceptionObject(JobOutputRefused::notAPlainFile('usage.log'));

        $this->whenTheOutputIsRead('pipe');
    }

    public function testAFileThatGrowsPastTheLimitAfterItsSizeWasCheckedIsRefusedAfterOneByteMoreThanTheLimit(): void
    {
        $this->expectExceptionObject(JobOutputRefused::tooLarge('usage.log', JobOutputDirectories::MAX_BYTES));

        $this->whenTheOutputIsRead('grown');
    }

    public function testAFileThatGrowsToExactlyTheLimitAfterItsSizeWasCheckedIsRead(): void
    {
        $output = $this->whenTheOutputIsRead('limit');

        self::assertSame(JobOutputDirectories::MAX_BYTES, strlen((string) $output->contents('usage.log')));
    }

    // The orchestrator's error handler turns the warning of a failed stat into an exception, so the test reads under one like it.
    public function testAFileTheJobRenamesAwayBetweenItsOpenAndItsCheckIsRefusedWithoutAnError(): void
    {
        set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message, 0, $level));

        try {
            $this->expectExceptionObject(JobOutputRefused::notAPlainFile('usage.log'));

            $this->whenTheOutputIsRead('vanished');
        } finally {
            restore_error_handler();
        }
    }

    protected function setUp(): void
    {
        SwappedOutputFiles::register();
    }

    protected function tearDown(): void
    {
        SwappedOutputFiles::unregister();
    }

    private function whenTheOutputIsRead(string $case): JobOutput
    {
        $root = SwappedOutputFiles::SCHEME.'://'.$case;

        return new JobOutputDirectories($root)->read($root.'/build-1');
    }
}
