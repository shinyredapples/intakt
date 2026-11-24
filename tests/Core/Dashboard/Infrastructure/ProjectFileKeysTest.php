<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\ProjectFileKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProjectFileKeys::class)]
final class ProjectFileKeysTest extends TestCase
{
    public function testEveryKeyOfAMapIsListedWithTheKeysAboveIt(): void
    {
        $keys = ProjectFileKeys::of(['budget' => ['ceilings' => ['weekly' => 80]]]);

        self::assertSame([['budget'], ['budget', 'ceilings'], ['budget', 'ceilings', 'weekly']], $keys);
    }

    public function testAListIsOneValueWhoseEntriesAreNoKeys(): void
    {
        $keys = ProjectFileKeys::of(['projects' => ['alpha' => ['protected_paths' => ['bin/check', '.github']]]]);

        self::assertSame([['projects'], ['projects', 'alpha'], ['projects', 'alpha', 'protected_paths']], $keys);
    }

    public function testANumericProjectNameIsListedAsAString(): void
    {
        $keys = ProjectFileKeys::of(['projects' => [7 => ['build' => ['tier' => 'strong']]]]);

        self::assertContains(['projects', '7', 'build', 'tier'], $keys);
    }

    public function testAnEmptyFileListsNoKey(): void
    {
        self::assertSame([], ProjectFileKeys::of([]));
    }
}
