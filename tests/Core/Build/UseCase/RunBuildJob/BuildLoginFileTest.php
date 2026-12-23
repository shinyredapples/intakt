<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginFile;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Job\Contract\JobInput;
use Intakt\Tests\Core\Build\OneLogin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(BuildLoginFile::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(JobInput::class)]
#[UsesClass(OneLogin::class)]
final class BuildLoginFileTest extends TestCase
{
    private string $folder = '';

    private MockClock $clock;

    public function testTheLoginIsMountedFromAFileOnlyItsOwnerReadsAndIsGoneAfterTheJob(): void
    {
        $seen = $this->logins()->whileMounted($this->login(), static fn (JobInput $login): array => [$login->hostPath, $login->containerPath, file_get_contents($login->hostPath), fileperms($login->hostPath) & 0o777]);

        self::assertSame([RunBuildJob::LOGIN, OneLogin::TOKEN, 0o600], array_slice($seen, 1));
        self::assertFileDoesNotExist($seen[0]);
    }

    public function testAJobWithoutALoginGetsNoInputAndLeavesNoFolder(): void
    {
        $inputs = $this->logins()->whileMounted(null, static fn (JobInput ...$login): int => count($login));

        self::assertSame(0, $inputs);
        self::assertDirectoryDoesNotExist($this->folder);
    }

    public function testTheLoginFileIsRemovedWhenTheJobFails(): void
    {
        try {
            $this->logins()->whileMounted($this->login(), static fn (JobInput $login): never => throw new RuntimeException('the job failed'));
        } catch (RuntimeException $failure) {
            self::assertSame('the job failed', $failure->getMessage());
        }

        self::assertSame([], $this->files());
    }

    public function testALoginAKilledWorkerLeftIsRemovedBeforeTheNextJobOnceNoJobCanStillNeedIt(): void
    {
        $limit = RunBuildJob::SECONDS + 60;
        $old = $this->leftBehind('old', $limit + 1);
        $young = $this->leftBehind('young', $limit - 1);

        $this->logins()->whileMounted($this->login(), static fn (JobInput $login): null => null);

        self::assertFileDoesNotExist($old);
        self::assertFileExists($young);
    }

    public function testAnOldLoginAnotherWorkerStillHoldsIsKept(): void
    {
        $held = $this->leftBehind('held', RunBuildJob::SECONDS + 3600);
        $handle = fopen($held, 'r');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        $this->logins()->whileMounted($this->login(), static fn (JobInput $login): null => null);

        self::assertFileExists($held);
        fclose($handle);
    }

    public function testALoginThatCannotBeWrittenRunsNoJobLeavesNoFileAndNamesNoValue(): void
    {
        $files = new class extends Filesystem {
            public function appendToFile(string $filename, $content, bool $lock = false): void
            {
                throw new IOException('the disk is full');
            }
        };

        try {
            $this->logins($files)->whileMounted($this->login(), static fn (JobInput $login): never => self::fail('a job without its login must not run'));
            self::fail('a login that cannot be written must stop the build');
        } catch (IOException $failure) {
            self::assertSame(['the disk is full', null], [$failure->getMessage(), $failure->getPrevious()]);
        }

        self::assertSame([], $this->files());
    }

    public function testALoginFileThatCannotBeRemovedHidesNeitherTheOutcomeNorTheFailureOfTheJob(): void
    {
        $files = new class extends Filesystem {
            /**
             * @param string|iterable<mixed> $files
             */
            public function remove(string|iterable $files): void
            {
                throw new IOException('the folder is read-only');
            }
        };

        self::assertSame('built', $this->logins($files)->whileMounted($this->login(), static fn (JobInput $login): string => 'built'));
        $this->expectExceptionObject(new RuntimeException('the job failed'));

        $this->logins($files)->whileMounted($this->login(), static fn (JobInput $login): never => throw new RuntimeException('the job failed'));
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-build-login-file-'.bin2hex(random_bytes(6));
        $this->clock = new MockClock();
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    private function logins(Filesystem $files = new Filesystem()): BuildLoginFile
    {
        return new BuildLoginFile($files, $this->clock, $this->folder);
    }

    private function login(): AccountLogin
    {
        return new OneLogin()->claudeCode();
    }

    private function leftBehind(string $name, int $secondsAgo): string
    {
        $file = $this->folder.'/build-login-'.$name;
        new Filesystem()->dumpFile($file, 'PLANT-old-login');
        touch($file, $this->clock->now()->getTimestamp() - $secondsAgo);

        return $file;
    }

    /**
     * @return list<string>
     */
    private function files(): array
    {
        return array_values(glob($this->folder.'/*') ?: []);
    }
}
