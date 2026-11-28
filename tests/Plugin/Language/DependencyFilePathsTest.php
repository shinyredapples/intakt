<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Language;

use Intakt\Plugin\Language\Contract\DependencyFilePaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DependencyFilePaths::class)]
final class DependencyFilePathsTest extends TestCase
{
    public function testThePathsKeepTheOrderTheLanguageNamesThem(): void
    {
        self::assertSame(['composer.json', 'composer.lock'], new DependencyFilePaths('composer.json', 'composer.lock')->paths);
    }

    public function testASinglePathIsEnough(): void
    {
        self::assertSame(['go.mod'], new DependencyFilePaths('go.mod')->paths);
    }
}
