<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\Contract\ReviewImageClisUnknown;
use Intakt\Core\Job\UseCase\BuildJobImage\CliManifest;
use Intakt\Core\Job\UseCase\BuildJobImage\JobImageNotBuilt;
use Intakt\Core\Job\UseCase\BuildJobImage\ManifestReviewImageClis;
use Intakt\Tests\Core\Job\ReviewImageManifestFixture;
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
        $manifest = ReviewImageManifestFixture::writeInto($this->folder, ['@openai/codex' => 'codex']);

        self::assertTrue(new ManifestReviewImageClis($manifest)->includes('codex'));
    }

    public function testACliThatNoPackageOfTheManifestProvidesIsNotInTheReviewImage(): void
    {
        $manifest = ReviewImageManifestFixture::writeInto($this->folder, ['@openai/codex' => 'codex']);

        self::assertFalse(new ManifestReviewImageClis($manifest)->includes('claude'));
    }

    public function testAManifestThatCannotBeUsedMakesTheReviewImageClisUnknown(): void
    {
        $manifest = $this->folder.'/package.json';

        $this->expectExceptionObject(ReviewImageClisUnknown::because(JobImageNotBuilt::unusableCliManifest($manifest, 'it cannot be read')));

        new ManifestReviewImageClis($manifest)->includes('codex');
    }

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir().'/intakt-review-image-clis-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->folder);
    }
}
