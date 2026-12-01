<?php

declare(strict_types=1);

namespace Intakt\Tests\Application;

use Doctrine\Migrations\Finder\GlobFinder;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

// Covers nothing because the migrations bundle loads migrations by path, so their classes do not exist when PHPUnit reads the attributes.
#[CoversNothing]
final class MigrationClassNamesTest extends TestCase
{
    // Doctrine records the class name as the version, so a file declaring another file's class is skipped where that version ran.
    public function testEveryMigrationDeclaresTheClassItsFileNames(): void
    {
        $directory = \dirname(__DIR__, 2).'/migrations';
        $files = glob($directory.'/Version*.php');
        self::assertNotFalse($files);

        $expected = array_map(static fn (string $file): string => 'DoctrineMigrations\\'.basename($file, '.php'), $files);
        $discovered = new GlobFinder()->findMigrations($directory, 'DoctrineMigrations');
        sort($expected);
        sort($discovered);

        self::assertSame($expected, $discovered);
    }
}
