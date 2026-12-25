<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Build\UseCase\BuildTask\HandBackFile;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildLoginFile;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Git\Contract\GitServices;
use Intakt\Core\HandBack\Contract\HandBackServices;
use Intakt\Core\HandBack\Infrastructure\GatesCaches;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckGatesCache;
use Intakt\Core\HandBack\UseCase\RunCheckJob\CheckHeadInJob;
use Intakt\Core\HandBack\UseCase\RunCheckJob\DependencyJobs;
use Intakt\Core\HandBack\UseCase\RunCheckJob\RunCheckJob;
use Intakt\Core\HandBack\UseCase\RunRegressionTests\RunRegressionTests;
use Intakt\Core\Job\Infrastructure\DockerJobMountProbe;
use Intakt\Core\Job\Infrastructure\JobOutputDirectories;
use Intakt\Core\Review\Infrastructure\HeadClones;
use Intakt\Core\Review\Infrastructure\ProbeFolder;
use Intakt\Core\Review\Infrastructure\ReviewJob;
use Intakt\Plugin\LocalGitForge\UseCase\BootHead\InstanceBoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

// The engine resolves a bind mount's source on its own host, so the user manual lists every var/ folder a job is handed, and this test keeps that list in step with the code (#4713).
#[CoversNothing]
final class JobMountSourcesTest extends TestCase
{
    private const string SECTION = '### Running Intakt in Docker with job containers';
    private const string PROJECT_VAR = '%kernel.project_dir%/var/';

    // Named, so a new class that hands a job a folder fails until its folder is in the manual too.
    private const array CALLERS = [InstanceBoot::class, RunCheckJob::class, CheckHeadInJob::class, RunRegressionTests::class, DependencyJobs::class, CheckGatesCache::class, ReviewJob::class, RunBuildJob::class, BuildLoginFile::class, ProbeFolder::class];

    // Read from the code instead of copied, so a moved folder fails the manual's list.
    private const array AUTOWIRED_ORIGINS = [JobOutputDirectories::class, ReviewJob::class, RunBuildJob::class, BuildLoginFile::class, HeadClones::class, InstanceBoot::class, HandBackFile::class, DependencyJobs::class, CheckGatesCache::class, GatesCaches::class];
    private const array PARAMETER_ORIGINS = [GitServices::class.'::MIRRORS_DIRECTORY', HandBackServices::class.'::DEPENDENCY_SNAPSHOTS_DIRECTORY'];

    // The data volume's path in the compose example, replaced by a scratch folder so the start can keep its generated secrets there.
    private const string DATA_VOLUME = '/app/var/data';

    // The stand-in for php exits with this status, so the start ends at its first php call, the migrations, which runs only after every environment check passed.
    private const int STOPPED_AT_THE_MIGRATIONS = 3;

    private string $directory;

    public function testTheManualListsEveryFolderAJobIsHanded(): void
    {
        self::assertSame($this->foldersInTheCode(), $this->foldersListedInTheManual());
    }

    public function testTheMountProbeChecksEveryFolderAJobIsHanded(): void
    {
        $probed = DockerJobMountProbe::FOLDERS;
        sort($probed);

        self::assertSame($this->foldersInTheCode(), $probed);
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

    // Both ways the example's names-only secrets can arrive: set in the shell that runs compose, or left unset so the start makes and keeps them.
    #[TestWith([true])]
    #[TestWith([false])]
    public function testTheImageStartsPastItsEnvironmentChecksWithTheComposeExample(bool $secretsSetInTheShell): void
    {
        $process = new Process(['env', '-i', ...$this->composeExampleEnvironment($secretsSetInTheShell), 'bash', dirname(__DIR__, 3).'/docker/entrypoint.sh'], $this->directory);
        $process->run();

        self::assertSame('', $process->getErrorOutput());
        self::assertSame(self::STOPPED_AT_THE_MIGRATIONS, $process->getExitCode());
        self::assertSame("bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration\n", new Filesystem()->readFile($this->directory.'/php-calls'));
        self::assertSame(!$secretsSetInTheShell, is_file($this->directory.'/data/app-secret') && is_file($this->directory.'/data/mercure-jwt-secret'));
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

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-job-mounts-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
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

    // Started under env -i with only the image's ENV lines and the example's environment, because a value from the test's own environment could hide one the example lacks.
    /**
     * @return list<string>
     */
    private function composeExampleEnvironment(bool $secretsSetInTheShell): array
    {
        $filesystem = new Filesystem();
        $filesystem->mkdir($this->directory.'/data');
        $filesystem->dumpFile($this->directory.'/bin/php', "#!/bin/bash\necho \"\$*\" >> ".escapeshellarg($this->directory.'/php-calls')."\nexit ".self::STOPPED_AT_THE_MIGRATIONS."\n");
        $filesystem->chmod($this->directory.'/bin/php', 0755);
        $environment = ['PATH' => $this->directory.'/bin:'.getenv('PATH'), ...$this->imageEnvironment(), ...$this->exampleEnvironment($secretsSetInTheShell)];

        return array_map(static fn (string $name, string $value): string => $name.'='.$value, array_keys($environment), $environment);
    }

    /**
     * @return array<string, string>
     */
    private function imageEnvironment(): array
    {
        preg_match('/^ENV (.+?)(?<!\\\\)$/ms', new Filesystem()->readFile(dirname(__DIR__, 3).'/Dockerfile'), $instruction);
        preg_match_all('/([A-Z_]+)=("[^"]*"|\S+)/', $instruction[1] ?? '', $pairs, PREG_SET_ORDER);
        self::assertNotEmpty($pairs, 'The Dockerfile has no ENV instruction.');

        return array_combine(array_column($pairs, 1), array_map(static fn (string $value): string => trim($value, '"'), array_column($pairs, 2)));
    }

    // A name without a value is passed from the shell, so it gets one only when the shell sets it; a path on the data volume moves to the scratch folder.
    /**
     * @return array<string, string>
     */
    private function exampleEnvironment(bool $secretsSetInTheShell): array
    {
        preg_match('/```yaml\n(.*?)\n```/s', $this->section(), $example);
        $service = Yaml::parse($example[1] ?? '');
        self::assertIsArray($service);
        $services = $service['services'] ?? null;
        self::assertIsArray($services);
        $service = $services['intakt'] ?? null;
        self::assertIsArray($service);
        self::assertContains('intakt-data:'.self::DATA_VOLUME, (array) ($service['volumes'] ?? []));
        $environment = [];

        foreach ((array) ($service['environment'] ?? []) as $name => $value) {
            $value ??= $secretsSetInTheShell ? str_repeat('a', 64) : null;
            if (is_string($value)) {
                $environment[(string) $name] = str_starts_with($value, self::DATA_VOLUME.'/') ? $this->directory.'/data'.substr($value, strlen(self::DATA_VOLUME)) : $value;
            }
        }

        return $environment;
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
