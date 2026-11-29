<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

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
    private const array PLAIN_FILE = ['dev' => 1, 'ino' => 7, 'mode' => 0o100600, 'size' => 4];

    public function testAFileTheJobLeavesAsItWasCheckedIsRead(): void
    {
        SwappedOutputFiles::register(self::PLAIN_FILE, self::PLAIN_FILE, 'read');

        $output = $this->whenTheOutputIsRead();

        self::assertSame('read', $output->contents('usage.log'));
    }

    public function testAFileTheJobReplacesWithALinkAfterItsCheckIsRefusedUnread(): void
    {
        SwappedOutputFiles::register(self::PLAIN_FILE, [...self::PLAIN_FILE, 'ino' => 8], 'the orchestrator\'s own file');

        $this->expectExceptionObject(JobOutputRefused::notAPlainFile('usage.log'));

        (void) $this->whenTheOutputIsRead();
    }

    public function testAFileTheJobReplacesWithANamedPipeAfterItsCheckIsRefusedUnread(): void
    {
        SwappedOutputFiles::register(self::PLAIN_FILE, [...self::PLAIN_FILE, 'mode' => 0o010600], 'pipe');

        $this->expectExceptionObject(JobOutputRefused::notAPlainFile('usage.log'));

        (void) $this->whenTheOutputIsRead();
    }

    public function testAFileThatGrowsPastTheLimitAfterItsSizeWasCheckedIsRefusedAfterOneByteMoreThanTheLimit(): void
    {
        SwappedOutputFiles::register(self::PLAIN_FILE, self::PLAIN_FILE, str_repeat('x', JobOutputDirectories::MAX_BYTES + 2));

        $this->expectExceptionObject(JobOutputRefused::tooLarge('usage.log', JobOutputDirectories::MAX_BYTES));

        (void) $this->whenTheOutputIsRead();
    }

    public function testAFileThatGrowsToExactlyTheLimitAfterItsSizeWasCheckedIsRead(): void
    {
        SwappedOutputFiles::register(self::PLAIN_FILE, self::PLAIN_FILE, str_repeat('x', JobOutputDirectories::MAX_BYTES));

        $output = $this->whenTheOutputIsRead();

        self::assertSame(JobOutputDirectories::MAX_BYTES, strlen((string) $output->contents('usage.log')));
    }

    protected function tearDown(): void
    {
        SwappedOutputFiles::unregister();
    }

    private function whenTheOutputIsRead(): JobOutput
    {
        return new JobOutputDirectories(SwappedOutputFiles::SCHEME.'://jobs')->read(SwappedOutputFiles::SCHEME.'://jobs/build-1');
    }
}
