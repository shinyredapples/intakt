<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\HandBack\Contract\HandBackServices;
use Intakt\Core\HandBack\UseCase\RunCheckJob\DependencyJobs;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\HandBack\UseCase\RunRegressionTests\RunRegressionTests;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\InstanceBoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// The engine resolves a bind mount's source on its own host, so the user manual lists every var/ folder a job is handed, and this test keeps that list in step with the code (#4713).
#[CoversNothing]
final class JobMountSourcesTest extends TestCase
{
    private const string SECTION = '### Running Intakt in Docker with job containers';
    private const string PROJECT_VAR = '%kernel.project_dir%/var/';

    // Named, so a new class that hands a job a folder fails until its folder is in the manual too.
    private const array CALLERS = [InstanceBoot::class, RunCheckJob::class, RunRegressionTests::class, DependencyJobs::class, ReviewJob::class, RunBuildJob::class];

    // Read from the code instead of copied, so a moved folder fails the manual's list.
    private const array AUTOWIRED_ORIGINS = [JobOutputDirectories::class, ReviewJob::class, RunBuildJob::class, HeadClones::class, InstanceBoot::class, HandBackFile::class, DependencyJobs::class];
    private const array PARAMETER_ORIGINS = [GitServices::class.'::MIRRORS_DIRECTORY', HandBackServices::class.'::DEPENDENCY_SNAPSHOTS_DIRECTORY'];

    public function testTheManualListsEveryFolderAJobIsHanded(): void
    {
        self::assertSame($this->foldersInTheCode(), $this->foldersListedInTheManual());
    }

    public function testTheComposeExampleMountsEveryListedFolderAtTheSamePath(): void
    {
        preg_match_all('#^\s+- /app/(var/[a-z-]+):/app/(var/[a-z-]+)$#m', $this->section(), $matches, PREG_SET_ORDER);
        $mounted = [];

        foreach ($matches as [, $host, $container]) {
            self::assertSame($host, $container);
            $mounted[] = $host;
        }

        sort($mounted);
        self::assertSame($this->foldersInTheCode(), $mounted);
    }

    public function testEveryClassThatHandsAJobAFolderIsKnown(): void
    {
        $callers = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 3).'/src'));

        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && 'php' === $file->getExtension() && 1 === preg_match('/new Job(?:Input|KeptFolder)\(/', (string) file_get_contents($file->getPathname()))) {
                $callers[] = $file->getBasename('.php');
            }
        }

        $known = array_map(static fn (string $class): string => new ReflectionClass($class)->getShortName(), self::CALLERS);
        sort($callers);
        sort($known);
        self::assertSame($known, $callers, 'A new class hands a job a folder: add its folder to the manual\'s "'.self::SECTION.'" and its origin to this test.');
    }

    /**
     * @return list<string>
     */
    private function foldersInTheCode(): array
    {
        $folders = [...array_merge(...array_map($this->autowiredFoldersOf(...), self::AUTOWIRED_ORIGINS)), ...array_map($this->parameterFolderOf(...), self::PARAMETER_ORIGINS)];
        $folders = array_values(array_unique($folders));
        sort($folders);

        return $folders;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function autowiredFoldersOf(string $class): array
    {
        $values = [];

        foreach (new ReflectionClass($class)->getConstructor()?->getParameters() ?? [] as $parameter) {
            foreach ($parameter->getAttributes(Autowire::class) as $attribute) {
                $values[] = $attribute->newInstance()->value;
            }
        }

        $paths = array_filter($values, static fn (mixed $value): bool => is_string($value) && str_starts_with($value, self::PROJECT_VAR));

        return array_values(array_map(static fn (string $path): string => 'var/'.substr($path, strlen(self::PROJECT_VAR)), $paths));
    }

    private function parameterFolderOf(string $constant): string
    {
        $services = (string) file_get_contents(dirname(__DIR__, 3).'/config/services.yaml');

        if (1 !== preg_match('#^\s+!php/const '.preg_quote($constant, '#').": '%kernel\\.project_dir%/(var/[a-z-]+)'$#m", $services, $match)) {
            self::fail($constant.' is no var/ folder in config/services.yaml.');
        }

        return $match[1];
    }

    /**
     * @return list<string>
     */
    private function foldersListedInTheManual(): array
    {
        preg_match_all('/^- `(var\/[a-z-]+)`: /m', $this->section(), $matches);
        $folders = $matches[1];
        sort($folders);

        return $folders;
    }

    private function section(): string
    {
        $manual = (string) file_get_contents(dirname(__DIR__, 3).'/docs/reference/user-manual.md');
        $start = strpos($manual, "\n".self::SECTION."\n");
        self::assertIsInt($start, 'The user manual has no "'.self::SECTION.'" section.');
        $end = strpos($manual, "\n## ", $start + 1);

        return substr($manual, $start, false === $end ? null : $end - $start);
    }
}
