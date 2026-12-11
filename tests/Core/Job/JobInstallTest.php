<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Infrastructure\InstallLabels;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\Infrastructure\SweepScope;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(JobInstall::class)]
#[CoversClass(DockerEngineFailed::class)]
#[CoversClass(InstallLabels::class)]
final class JobInstallTest extends TestCase
{
    private string $root = '';

    public function testTheFirstUseMakesAnIdThatALaterReaderOfTheSameFolderKeeps(): void
    {
        $file = $this->root.'/data/install-id';

        $id = new JobInstall($file)->id();

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $id);
        self::assertSame($id, new JobInstall($file)->id());
        self::assertSame([$file], glob($this->root.'/data/{,.}*install-id*', GLOB_BRACE));
    }

    public function testTheLabelsOfAnInstallTakeItsOwnJobsUnlabeledOnesOnlyAsLegacyAndNeverAnotherInstalls(): void
    {
        $labels = new JobInstall(FakeDockerEngine::INSTALL)->labels();

        self::assertSame(['intakt.job' => 'build-1', 'intakt.install' => FakeDockerEngine::INSTALL_ID], $labels->onto(['intakt.job' => 'build-1', 'intakt.install' => FakeDockerEngine::OTHER_INSTALL_ID]));
        self::assertSame('build-1', $labels->jobOf(['Labels' => ['intakt.job' => 'build-1', 'intakt.install' => FakeDockerEngine::INSTALL_ID]])?->value);
        self::assertNull($labels->jobOf(['Labels' => ['intakt.job' => 'build-2']]));
        self::assertSame('build-2', $labels->jobOf(['Labels' => ['intakt.job' => 'build-2']], SweepScope::WithUnlabeled)?->value);
        self::assertNull($labels->jobOf(['Labels' => ['intakt.job' => 'build-3', 'intakt.install' => FakeDockerEngine::OTHER_INSTALL_ID]], SweepScope::WithUnlabeled));
        self::assertNull($labels->jobOf(['Labels' => ['intakt.job' => 'build-3', 'intakt.install' => FakeDockerEngine::OTHER_INSTALL_ID]]));
        self::assertNull($labels->jobOf(['Labels' => ['intakt.job' => 'build-4', 'intakt.install' => null]]));
        self::assertNull($labels->jobOf(['Labels' => ['intakt.job' => '../etc', 'intakt.install' => FakeDockerEngine::INSTALL_ID]]));
    }

    public function testTwoInstallsGetDifferentIds(): void
    {
        self::assertNotSame(new JobInstall($this->root.'/one/install-id')->id(), new JobInstall($this->root.'/two/install-id')->id());
    }

    public function testAnIdAnotherStartStoredFirstIsKept(): void
    {
        new Filesystem()->dumpFile($this->root.'/install-id', FakeDockerEngine::OTHER_INSTALL_ID);

        self::assertSame(FakeDockerEngine::OTHER_INSTALL_ID, new JobInstall($this->root.'/install-id')->id());
    }

    public function testAStoredValueThatIsNoInstallIdIsRefusedAndKept(): void
    {
        new Filesystem()->dumpFile($this->root.'/install-id', 'not an id');

        try {
            new JobInstall($this->root.'/install-id')->id();
            self::fail('A broken install id must be refused.');
        } catch (DockerEngineFailed $failure) {
            self::assertStringContainsString($this->root.'/install-id', $failure->getMessage());
            self::assertStringEqualsFile($this->root.'/install-id', 'not an id');
        }
    }

    public function testAnUnreadableIdIsRefused(): void
    {
        new Filesystem()->mkdir($this->root.'/install-id');

        $this->expectException(DockerEngineFailed::class);

        new JobInstall($this->root.'/install-id')->id();
    }

    public function testAFolderThatCannotHoldTheIdIsRefused(): void
    {
        new Filesystem()->dumpFile($this->root.'/data', 'a file where the folder should be');

        $this->expectException(DockerEngineFailed::class);

        new JobInstall($this->root.'/data/install-id')->id();
    }

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/intakt-install-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
    }
}
