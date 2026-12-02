<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\ProjectFileKeys;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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

    public function testADashedKeyIsListedUnderscoredAsTheTreesNormalizeIt(): void
    {
        self::assertContains(['github', 'reserve_percent'], ProjectFileKeys::of(['github' => ['reserve-percent' => 5]]));
    }

    public function testADashedKeyBesideItsUnderscoredSpellingStaysAsWritten(): void
    {
        $keys = ProjectFileKeys::of(['github' => ['reserve-percent' => 5, 'reserve_percent' => 6]]);

        self::assertContains(['github', 'reserve-percent'], $keys);
        self::assertContains(['github', 'reserve_percent'], $keys);
    }

    public function testProjectWindowAndModelNamesKeepTheirDashes(): void
    {
        $keys = ProjectFileKeys::of(['projects' => ['my-app' => ['build' => ['escalate-on' => []]]], 'budget' => ['ceilings' => ['five-hour' => 80], 'prices' => ['gpt-x' => ['cache-read' => 1]]]]);

        self::assertContains(['projects', 'my-app', 'build', 'escalate_on'], $keys);
        self::assertContains(['budget', 'ceilings', 'five-hour'], $keys);
        self::assertContains(['budget', 'prices', 'gpt-x', 'cache_read'], $keys);
    }

    public function testAListOfProjectEntriesIsReadUnderTheKeyEachTreeGivesThem(): void
    {
        $keys = ProjectFileKeys::of(['projects' => [['name' => 'alpha', 'review_size_limit' => 5, 'build' => ['tier' => 'strong']]]]);

        self::assertContains(['projects', 'alpha', 'review_size_limit'], $keys);
        self::assertContains(['projects', '0', 'build', 'tier'], $keys);
        self::assertNotContains(['projects', 'alpha', 'build', 'tier'], $keys);
    }

    public function testAPercentKeyLeavesTheContainerAsWritten(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('k', ProjectFileKeys::escaped(['projects' => ['%a%' => ['name' => 'alpha', 'tiers' => []]]]));
        $container->compile();

        self::assertSame([['projects'], ['projects', '%a%'], ['projects', '%a%', 'name'], ['projects', 'alpha', 'tiers']], $container->getParameterBag()->get('k'));
    }

    public function testABooleanOrDecimalNameIsKeyedAsTheTreeKeysIt(): void
    {
        $keys = ProjectFileKeys::of(['projects' => ['a' => ['name' => true, 'tiers' => [], 'watch' => ['name' => 1.5]], 'b' => ['name' => 1.5, 'review_size_limit' => 5, 'review_job' => ['name' => true]]]]);

        foreach ([['1', 'tiers'], ['1.5', 'review_size_limit'], ['1.5', 'watch'], ['1', 'review_job']] as [$name, $setting]) {
            self::assertContains(['projects', $name, $setting], $keys);
        }
    }

    public function testARenameMovesOnlyTheKeysOfTreesThatReadTheName(): void
    {
        $keys = ProjectFileKeys::of(['projects' => ['original' => ['name' => 'renamed', 'build' => ['tier' => 'strong'], 'mode' => 'live', 'review_size_limit' => 5, 'watch' => ['name' => 'watched', 'eligibility-label' => 'ready']]]]);

        self::assertContains(['projects', 'original', 'build', 'tier'], $keys);
        self::assertContains(['projects', 'original', 'mode'], $keys);
        self::assertContains(['projects', 'renamed', 'review_size_limit'], $keys);
        self::assertContains(['projects', 'watched', 'watch', 'eligibility_label'], $keys);
        self::assertNotContains(['projects', 'renamed', 'build', 'tier'], $keys);
    }
}
