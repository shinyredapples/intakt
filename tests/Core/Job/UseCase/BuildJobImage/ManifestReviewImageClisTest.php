<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\Contract\ReviewImageClisUnknown;
use Intakt\Core\Job\UseCase\BuildJobImage\CliManifest;
use Intakt\Core\Job\UseCase\BuildJobImage\JobImageNotBuilt;
use Intakt\Core\Job\UseCase\BuildJobImage\ManifestReviewImageClis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(ManifestReviewImageClis::class)]
#[UsesClass(CliManifest::class)]
#[UsesClass(JobImageNotBuilt::class)]
#[UsesClass(ReviewImageClisUnknown::class)]
final class ManifestReviewImageClisTest extends TestCase
{
    private string $folder = '';

    public function testTheShippedManifestPutsClaudeAndCodexIntoTheReviewImage(): void
    {
        $clis = new ManifestReviewImageClis();

        self::assertTrue($clis->includes('claude'));
        self::assertTrue($clis->includes('codex'));
    }

    public function testACliThatAPackageOfTheManifestProvidesIsInTheReviewImage(): void
    {
        $this->givenAnImageWith(['@openai/codex' => 'codex']);

        self::assertTrue(new ManifestReviewImageClis($this->folder.'/package.json')->includes('codex'));
    }

    public function testACliThatNoPackageOfTheManifestProvidesIsNotInTheReviewImage(): void
    {
        $this->givenAnImageWith(['@openai/codex' => 'codex']);

        self::assertFalse(new ManifestReviewImageClis($this->folder.'/package.json')->includes('claude'));
    }

    public function testAManifestThatCannotBeUsedMakesTheReviewImageClisUnknown(): void
    {
        $this->expectException(ReviewImageClisUnknown::class);
        $this->expectExceptionMessage('The CLIs of the review image are unknown: The CLI manifest '.$this->folder.'/package.json cannot be used: it cannot be read.');

        new ManifestReviewImageClis($this->folder.'/package.json')->includes('codex');
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-review-image-clis-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }

    /**
     * @param array<string, string> $executables
     */
    private function givenAnImageWith(array $executables): void
    {
        $packages = [];

        foreach ($executables as $package => $executable) {
            $packages['node_modules/'.$package] = ['version' => '1.0.0', 'bin' => [$executable => 'bin/'.$executable]];
        }

        new Filesystem()->dumpFile($this->folder.'/package.json', json_encode(['dependencies' => array_fill_keys(array_keys($executables), '1.0.0')], JSON_THROW_ON_ERROR));
        new Filesystem()->dumpFile($this->folder.'/package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => $packages], JSON_THROW_ON_ERROR));
    }
}
