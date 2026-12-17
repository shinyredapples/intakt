<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ProjectCopy::class)]
final class ProjectCopyTest extends TestCase
{
    private const string ROOT = __DIR__.'/../..';

    private string $project;

    public function testAVendorLeftByAnEarlierRunOfTheSharedProjectIsReplacedByTheCheckouts(): void
    {
        new Filesystem()->dumpFile($this->project.'/vendor/stale-marker', 'from an older checkout');

        $this->refresh();

        self::assertFileDoesNotExist($this->project.'/vendor/stale-marker');
        self::assertFileExists($this->project.'/vendor/autoload.php');
    }

    public function testAVendorWithOtherPackagesThanTheCheckoutsIsReplacedEvenWhenItsAutoloadFileIsTheCheckouts(): void
    {
        $this->refresh();
        $vendor = $this->project.'/vendor';
        new Filesystem()->remove($vendor.'/composer/installed.json');
        new Filesystem()->dumpFile($vendor.'/composer/installed.json', '[]');
        new Filesystem()->dumpFile($vendor.'/stale-marker', 'from an older checkout');

        $this->refresh();

        self::assertFileDoesNotExist($vendor.'/stale-marker');
        self::assertFileEquals(self::ROOT.'/vendor/composer/installed.json', $vendor.'/composer/installed.json');
    }

    public function testAVendorCopiedWithoutLinksIsReusedWhenItsPackagesAreTheCheckouts(): void
    {
        $this->refresh();
        $autoload = $this->project.'/vendor/autoload.php';
        new Filesystem()->remove($autoload);
        new Filesystem()->copy(self::ROOT.'/vendor/autoload.php', $autoload);
        clearstatcache();
        $copied = fileinode($autoload);

        $this->refresh();

        clearstatcache();
        self::assertSame($copied, fileinode($autoload));
    }

    // Because the package links point into the checkout that made them, a folder left by another checkout with the same packages would load that checkout's code.
    public function testAVendorLinkedToAnotherCheckoutWithTheSamePackagesIsReplaced(): void
    {
        $other = $this->project.'-other-checkout';
        $filesystem = new Filesystem();
        $filesystem->copy(self::ROOT.'/vendor/composer/installed.json', $other.'/vendor/composer/installed.json');
        $filesystem->dumpFile($other.'/vendor/other-package/marker', 'from the other checkout');
        $filesystem->copy(self::ROOT.'/composer.json', $other.'/composer.json');

        try {
            ProjectCopy::refresh($other, $this->project, 'composer.json');
            $this->refresh();
        } finally {
            $filesystem->remove($other);
        }

        self::assertFileDoesNotExist($this->project.'/vendor/other-package');
        self::assertSame(realpath(self::ROOT.'/vendor/symfony'), realpath($this->project.'/vendor/symfony'));
    }

    public function testRefreshingFromAnEarlierCopyLeavesThatCopysMarkerAsItWas(): void
    {
        $this->refresh();
        $marker = $this->project.'/vendor/.copied-from';
        $before = file_get_contents($marker);
        $next = $this->project.'-next';
        new Filesystem()->mkdir($next);

        try {
            ProjectCopy::refresh($this->project, $next, 'composer.json');
            self::assertFalse(is_link($next.'/vendor/.copied-from'));
        } finally {
            new Filesystem()->remove($next);
        }

        self::assertSame($before, file_get_contents($marker));
    }

    // Because bin/check --reuse counts each file's inode change time, a copy that links the checkout's files would keep Intakt's own full check from recording its pass.
    public function testACopyLeavesTheInodesOfTheCheckoutsVendorFilesAsTheyWere(): void
    {
        $before = $this->inodeOfTheCheckoutsAutoloadFile();

        $this->refresh();

        self::assertSame($before, $this->inodeOfTheCheckoutsAutoloadFile());
    }

    // Because a full vendor copy per test process filled the CI's 1 GB temporary directory when several of these classes ran side by side.
    public function testTheCopysPackagesLinkToTheCheckoutsWhileItsAutoloadFilesAreItsOwn(): void
    {
        $this->refresh();
        $vendor = $this->project.'/vendor';

        self::assertTrue(is_link($vendor.'/symfony'));
        self::assertSame(realpath(self::ROOT.'/vendor/symfony'), realpath($vendor.'/symfony'));
        self::assertFalse(is_link($vendor.'/composer'));
        self::assertFalse(is_link($vendor.'/autoload.php'));
        self::assertFalse(is_link($vendor.'/bin'));
        self::assertSame(realpath($this->project), dirname((string) realpath($vendor.'/composer'), 2));
    }

    public function testAFailedCopyReportsTheErrorOutputOfTheCopy(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^copying the project to .+ failed with exit code 1: .*no-such-path/');

        ProjectCopy::refresh(self::ROOT, $this->project, 'no-such-path');
    }

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir().'/intakt-project-copy-test-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->project);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->project);
    }

    /**
     * @return array{nlink: int, ctime: int}
     */
    private function inodeOfTheCheckoutsAutoloadFile(): array
    {
        clearstatcache();
        $status = stat(self::ROOT.'/vendor/autoload.php');
        self::assertIsArray($status);

        return ['nlink' => $status['nlink'], 'ctime' => $status['ctime']];
    }

    private function refresh(): void
    {
        ProjectCopy::refresh(self::ROOT, $this->project, 'composer.json');
    }
}
