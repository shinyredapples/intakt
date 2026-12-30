<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\PhpLanguage;

use Intakt\Plugin\Language\Contract\DependencyFinding;
use Intakt\Plugin\PhpLanguage\Contract\PhpLanguageServices;
use Intakt\Tests\Support\CompiledContainers;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Component\Config\Exception\LoaderLoadException;
use Symfony\Component\Filesystem\Filesystem;

// The setting as the container is built, so an owner value that no longer arrives is seen by a test and not only by the owner.
#[CoversNothing]
final class ComposerPolicySettingTest extends KernelTestCase
{
    private ?CompiledContainers $compiled = null;

    private string $file = '';

    private mixed $savedConfig = null;

    public function testTheDefaultsArriveWhenTheOwnerSetsNone(): void
    {
        $this->bootWith('');

        self::assertSame(['symfony', 'doctrine'], self::getContainer()->getParameter(PhpLanguageServices::TRUSTED_VENDORS));
    }

    public function testTheOwnersVendorsArriveFromTheProjectFile(): void
    {
        $this->bootWith("composer_policy:\n    trusted_vendors: [acme]\n");

        self::assertSame(['acme'], self::getContainer()->getParameter(PhpLanguageServices::TRUSTED_VENDORS));
        $after = ComposerFiles::sample()->requiring('symfony/tool', '^1.0')->locking(ComposerFiles::entry('symfony/tool', '1.0.0', LockedCommits::OTHER));
        $decision = self::getContainer()->get('test.intakt.language')->decideDependencies([ComposerFiles::sample()->files()], $after->files());
        self::assertEquals([new DependencyFinding('symfony/tool', 'is not from a trusted vendor')], $decision->findings);
        self::assertContains('library', self::getContainer()->getParameter(PhpLanguageServices::PACKAGE_TYPES));
    }

    public function testTheOwnersPackageTypesArriveFromTheProjectFile(): void
    {
        $this->bootWith("composer_policy:\n    package_types: [metapackage]\n");

        self::assertSame(['metapackage'], self::getContainer()->getParameter(PhpLanguageServices::PACKAGE_TYPES));
    }

    public function testAnInvalidVendorStopsTheStart(): void
    {
        $this->expectException(LoaderLoadException::class);

        $this->bootWith("composer_policy:\n    trusted_vendors: ['Acme/']\n");
    }

    public function testTheSharedCachePathIsRestoredAfterTheOwnersSetting(): void
    {
        $shared = $_SERVER['APP_CACHE_DIR'] ?? null;
        $compiled = $this->bootWith("composer_policy:\n    trusted_vendors: [acme]\n");

        $compiled->restoreTheSharedCache();

        self::assertSame($shared, $_SERVER['APP_CACHE_DIR'] ?? null);
    }

    protected function setUp(): void
    {
        $this->savedConfig = $_SERVER['INTAKT_CONFIG'] ?? null;
        $this->file = sys_get_temp_dir().'/intakt-composer-policy-'.bin2hex(random_bytes(4)).'.yaml';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['INTAKT_CONFIG']);
        if (null !== $this->savedConfig) {
            $_SERVER['INTAKT_CONFIG'] = $this->savedConfig;
        }

        parent::tearDown();
        $this->compiled?->restoreTheSharedCache();
        $this->compiled?->remove();
        new Filesystem()->remove($this->file);
    }

    private function bootWith(string $contents): CompiledContainers
    {
        new Filesystem()->dumpFile($this->file, $contents);
        $_SERVER['INTAKT_CONFIG'] = $this->file;
        $compiled = $this->compiledContainers();
        $this->compiled = $compiled;
        $compiled->useFor([$contents]);
        self::bootKernel();

        return $compiled;
    }

    private function compiledContainers(): CompiledContainers
    {
        return CompiledContainers::beside(self::createKernel()->getCacheDir(), 'composer-policy');
    }
}
