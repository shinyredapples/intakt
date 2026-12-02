<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\Mode;
use Intakt\Gates\RectorGate;
use Intakt\Gates\RectorPathBatches;
use Intakt\Gates\RectorPathsFile;
use Intakt\Gates\Workspace;
use Intakt\Tests\Support\ConsoleDisplay;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Filesystem\Filesystem;

#[CoversClass(RectorGate::class)]
#[CoversClass(RectorPathBatches::class)]
#[CoversClass(RectorPathsFile::class)]
#[UsesClass(ConsoleDisplay::class)]
final class RectorGateTest extends SandboxTestCase
{
    public function testAClassNameWrittenAsAStringFailsTheRectorDryRun(): void
    {
        $this->assertRejectedBy('rector', 'class-name-as-string', 'StringClassNameToClassConstantRector');
    }

    public function testDeadCodeFailsTheRectorDryRun(): void
    {
        $this->assertRejectedBy('rector', 'dead-code', 'RemoveUnusedVariableAssignRector');
    }

    // Because Rector passes its command-line paths to every parallel worker in one shell string, which Linux caps at 128 KiB.
    public function testAFileListLongerThanOneShellArgumentStillReachesEveryWorker(): void
    {
        $sandbox = $this->emptySandbox();
        $this->writeMoreClassesThanOneShellArgumentNames($sandbox);

        $run = $sandbox->check('--only=rector');

        self::assertTrue($run->failed('rector'), $run->output());
        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $run->findingsOf('rector'));
    }

    public function testAListTooLongForOneRunPassesWhenEveryFileIsClean(): void
    {
        $sandbox = $this->emptySandbox();
        $this->writeClassesForTwoBatches($sandbox);
        $cache = $sandbox->root.'/gates-cache';

        $run = $sandbox->checkWith(['INTAKT_GATES_CACHE' => $cache], '--only=rector');

        self::assertFalse($run->failed('rector'), $run->output());
        self::assertSame([$cache.'/rector', $cache.'/rector-2'], glob($cache.'/rector{,-[0-9]*}', GLOB_BRACE));
        self::assertCount(3, (array) glob($cache.'/rector-paths/*.json'));
    }

    public function testFindingsOfEveryBatchAreReportedTogether(): void
    {
        $sandbox = $this->emptySandbox();
        $folder = $this->writeClassesForTwoBatches($sandbox);
        $sandbox->write('src/A.php', $this->deadCode());
        $sandbox->write($folder.'Z.php', $this->deadCode());

        $findings = $sandbox->gateResult(new RectorGate())->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('src/A.php would be changed by RemoveUnusedVariableAssignRector', $findings[0]);
        self::assertStringStartsWith($folder.'Z.php would be changed by RemoveUnusedVariableAssignRector', $findings[1]);
    }

    // Because the parent is in the second batch and no autoloader knows it, the child in the first one gets its finding only when Rector can still resolve it.
    public function testAClassOfAnotherBatchIsResolvedAsInOneRun(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('src/Child.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nfinal class Child extends Parental\n{\n    public function shown(): string\n    {\n        return (string) \$this->name();\n    }\n}\n");
        $parent = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nabstract class Parental\n{\n    public function name(): string\n    {\n        return 'name';\n    }\n}\n";
        $sandbox->write('src/Parental.php', $parent);
        $inOneRun = $sandbox->gateResult(new RectorGate())->findings;
        unlink($sandbox->root.'/src/Parental.php');
        $sandbox->write($this->writeClassesForTwoBatches($sandbox).'Parental.php', $parent);

        self::assertCount(1, $inOneRun);
        self::assertStringStartsWith('src/Child.php would be changed by ', $inOneRun[0]);
        self::assertSame($inOneRun, $sandbox->gateResult(new RectorGate())->findings);
    }

    public function testAFileOfTheSecondBatchThatIsGoneFailsTheGateAndKeepsTheOtherFindings(): void
    {
        $sandbox = $this->emptySandbox();
        $last = $this->writeClassesForTwoBatches($sandbox, 'tree/').'Z.php';
        $sandbox->write('tree/src/A.php', $this->deadCode());
        $sandbox->write('tree/'.$last, $this->deadCode());
        $home = dirname(__DIR__, 2);
        $sandbox->write('home/config/gates/rector.php', '<?php if ("1" === getenv("INTAKT_RECTOR_BATCH") && is_file('.var_export($last, true).')) { unlink('.var_export($last, true).'); } return require '.var_export($home.'/config/gates/rector.php', true).';');
        mkdir($sandbox->root.'/home/vendor/bin', 0o755, true);
        symlink($home.'/vendor/bin/rector', $sandbox->root.'/home/vendor/bin/rector');

        $findings = new RectorGate()->run(new Workspace($sandbox->root.'/tree', $sandbox->root.'/home', Mode::Full, null))->findings;

        self::assertCount(2, $findings);
        self::assertStringStartsWith('tool failed: ', $findings[0]);
        self::assertStringStartsWith('src/A.php would be changed by RemoveUnusedVariableAssignRector', $findings[1]);
    }

    // Because only the gate may say which files a batch resolves classes from.
    public function testACallersOwnListOfEveryFileNeverReachesASingleRun(): void
    {
        $sandbox = $this->sandboxWith('dead-code');

        $run = $sandbox->checkWith(['INTAKT_RECTOR_EVERY_FILE' => '/no/such/list.json'], '--only=rector');

        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $run->findingsOf('rector'));
    }

    // Because a run that died while writing could leave a partial list under the name the next run with the same files looks for.
    public function testAPartlyWrittenPathsFileUnderItsFinalNameNeverLetsTheGatePassWithFewerFiles(): void
    {
        $sandbox = $this->sandboxWith('dead-code');
        $folder = sys_get_temp_dir().'/rector-partial-paths-'.getmypid();
        $cache = ['INTAKT_GATES_CACHE' => $folder];
        $sandbox->write('src/Clean.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nfinal class Clean\n{\n}\n");

        try {
            $sandbox->checkWith($cache, '--only=rector');
            $written = glob($folder.'/rector-paths/*.json');
            self::assertIsArray($written);
            self::assertCount(1, $written);
            file_put_contents($written[0], '["src/Clean.php"');

            $run = $sandbox->checkWith($cache, '--only=rector');
        } finally {
            new Filesystem()->remove($folder);
        }

        self::assertTrue($run->failed('rector'), $run->output());
        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $run->findingsOf('rector'));
    }

    // Because Rector with no paths of its own checks nothing and reports success.
    public function testRectorFailsItsRunWhenThePathsFileHoldsNoPaths(): void
    {
        $sandbox = $this->sandboxWith('dead-code');
        $sandbox->write('paths.json', '[]');

        self::assertThat($this->rectorErrorFor($sandbox, $sandbox->root.'/paths.json'), ConsoleDisplay::shows('holds no list of paths'));
    }

    // Because a list with one path per line would split this name in two and check neither half.
    public function testAFileWhoseNameHoldsANewlineStillGetsItsDeadCodeFinding(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write("src/Line\nBreak.php", (string) file_get_contents(__DIR__.'/Fixtures/dead-code/src/Report.php.fixture'));

        $run = $sandbox->check('--only=rector');

        self::assertTrue($run->failed('rector'), $run->output());
        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $run->findingsOf('rector'));
    }

    // Because Rector runs in the checked root while bin/check resolves a relative gates cache against its own directory.
    public function testARelativeGatesCacheWithAnotherRootStillChecksEveryFile(): void
    {
        $sandbox = $this->sandboxWith('dead-code');
        $relative = 'var/rector-relative-cache-'.getmypid();
        $home = dirname(__DIR__, 2);

        try {
            $run = $sandbox->checkWith(['INTAKT_GATES_CACHE' => $relative], '--only=rector');
        } finally {
            new Filesystem()->remove($home.'/'.$relative);
        }

        self::assertTrue($run->failed('rector'), $run->output());
        self::assertStringContainsString('RemoveUnusedVariableAssignRector', $run->findingsOf('rector'));
    }

    // Because a paths file that cannot be written must fail the gate with its reason, not end the gate's process.
    public function testAPathsFileThatCannotBeWrittenFailsTheGateWithItsReason(): void
    {
        $sandbox = $this->sandboxWith('dead-code');
        $folder = sys_get_temp_dir().'/rector-unwritable-paths-'.getmypid();
        new Filesystem()->mkdir($folder);
        file_put_contents($folder.'/rector-paths', 'a file where the folder belongs');

        try {
            $run = $sandbox->checkWith(['INTAKT_GATES_CACHE' => $folder], '--only=rector');
        } finally {
            new Filesystem()->remove($folder);
        }

        self::assertTrue($run->failed('rector'), $run->output());
        self::assertStringContainsString('cannot write the rector paths file', $run->findingsOf('rector'));
    }

    // Because the first batch already found something, a second batch whose list cannot be written fails the gate first and keeps that finding.
    public function testABatchListThatCannotBeWrittenKeepsTheFindingsOfTheBatchesBefore(): void
    {
        $sandbox = $this->emptySandbox();
        $this->writeClassesForTwoBatches($sandbox, 'tree/');
        $sandbox->write('tree/src/A.php', $this->deadCode());
        $this->writeRectorThatPrints($sandbox, '$paths = getenv("INTAKT_GATES_CACHE")."/rector-paths"; rename($paths, $paths."-old"); file_put_contents($paths, "a file where the folder belongs");', '{"file_diffs":[{"file":"src/A.php","applied_rectors":["ExampleRector"]}]}');

        $findings = $this->findingsWithCache($sandbox);

        self::assertCount(2, $findings);
        self::assertStringStartsWith('tool failed: cannot write the rector paths file', $findings[0]);
        self::assertSame('src/A.php would be changed by ExampleRector', $findings[1]);
    }

    // Because a worker that crashed is reported in the errors of Rector's JSON without a file, and must not sort in among the findings.
    public function testAnErrorThatNamesNoFileIsAFailureOfTheToolAndComesFirst(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->write('tree/src/A.php', $this->deadCode());
        $this->writeRectorThatPrints($sandbox, '', '{"errors":[{"message":"Worker failed","file":null},{"message":"Syntax error","file":"src/B.php"}],"file_diffs":[{"file":"src/A.php","applied_rectors":["ExampleRector"]}]}');

        self::assertSame(['tool failed: Worker failed', 'src/A.php would be changed by ExampleRector', 'src/B.php Syntax error'], $this->findingsWithCache($sandbox));
    }

    private function rectorErrorFor(Sandbox $sandbox, string $pathsFile): string
    {
        $home = dirname(__DIR__, 2);
        $environment = ['INTAKT_RECTOR_PATHS_FILE' => $pathsFile, 'INTAKT_GATES_CACHE' => $sandbox->root.'/gates-cache'];

        $result = $sandbox->runScript($home.'/vendor/bin/rector process --dry-run --no-progress-bar --config='.$home.'/config/gates/rector.php', $environment);

        self::assertNotSame(0, $result->exitCode, $result->output);

        return $result->output.$result->errors;
    }

    private function writeRectorThatPrints(Sandbox $sandbox, string $before, string $report): void
    {
        $sandbox->write('home/vendor/bin/rector', '#!'.PHP_BINARY."\n<?php\n".$before."\necho ".var_export($report, true).";\nexit(2);\n");
        chmod($sandbox->root.'/home/vendor/bin/rector', 0o755);
    }

    /**
     * @return list<string>
     */
    private function findingsWithCache(Sandbox $sandbox): array
    {
        $previous = getenv('INTAKT_GATES_CACHE');
        putenv('INTAKT_GATES_CACHE='.$sandbox->root.'/gates-cache');

        try {
            return new RectorGate()->run(new Workspace($sandbox->root.'/tree', $sandbox->root.'/home', Mode::Full, null))->findings;
        } finally {
            putenv(false === $previous ? 'INTAKT_GATES_CACHE' : 'INTAKT_GATES_CACHE='.$previous);
        }
    }

    private function deadCode(): string
    {
        return (string) file_get_contents(__DIR__.'/Fixtures/dead-code/src/Report.php.fixture');
    }

    private function writeClassesForTwoBatches(Sandbox $sandbox, string $under = ''): string
    {
        $folder = 'src/'.str_repeat(str_repeat('b', 200).'/', 10);

        for ($index = 10; $index < 40; ++$index) {
            $sandbox->write($under.$folder.'Clean'.$index.'.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nfinal class Clean{$index}\n{\n}\n");
        }

        return $folder;
    }

    private function writeMoreClassesThanOneShellArgumentNames(Sandbox $sandbox): void
    {
        $folder = 'src/'.str_repeat('a_folder_with_a_long_name/', 5);

        for ($index = 0; $index < 1_000; ++$index) {
            $sandbox->write($folder.'Clean'.$index.'.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Intakt\\Sample;\n\nfinal class Clean{$index}\n{\n}\n");
        }

        $sandbox->write($folder.'Report.php', (string) file_get_contents(__DIR__.'/Fixtures/dead-code/src/Report.php.fixture'));

        self::assertGreaterThan(128 * 1024, 1_001 * strlen($folder.'Clean1000.php '));
    }
}
