<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Language;

use Intakt\Plugin\Language\Contract\DependencyFile;
use Intakt\Plugin\Language\Contract\DependencyFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DependencyFiles::class)]
#[UsesClass(DependencyFile::class)]
final class DependencyFilesTest extends TestCase
{
    public function testAFileTheRevisionHoldsReadsAsItsContents(): void
    {
        $files = new DependencyFiles(new DependencyFile('composer.json', '{}'), new DependencyFile('composer.lock', '[]'));

        self::assertSame('[]', $files->of('composer.lock'));
    }

    public function testAPathTheRevisionDoesNotHoldReadsAsNull(): void
    {
        self::assertNull(new DependencyFiles(new DependencyFile('composer.json', '{}'))->of('composer.lock'));
    }

    public function testAnEmptyFileReadsAsAnEmptyStringNotAsMissing(): void
    {
        self::assertSame('', new DependencyFiles(new DependencyFile('composer.lock', ''))->of('composer.lock'));
    }

    public function testAPathGivenTwiceKeepsItsLastContentsOnce(): void
    {
        $files = new DependencyFiles(new DependencyFile('composer.lock', 'old'), new DependencyFile('composer.lock', 'new'));

        self::assertEquals([new DependencyFile('composer.lock', 'new')], $files->files());
    }
}
