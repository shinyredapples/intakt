<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\FoldersOnce;
use Intakt\Gates\FullReport;
use Intakt\Gates\GateSlots;
use Intakt\Gates\JsonNode;
use Intakt\Gates\Options;
use Intakt\Gates\PassedTree;
use Intakt\Gates\RawResult;
use Intakt\Gates\TreeFingerprint;
use Intakt\Gates\TreeWalk;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\NativeClock;

#[CoversClass(CheckCommand::class)]
#[CoversClass(Options::class)]
#[UsesClass(FoldersOnce::class)]
#[UsesClass(PassedTree::class)]
#[UsesClass(RawResult::class)]
#[UsesClass(TreeFingerprint::class)]
#[UsesClass(TreeWalk::class)]
#[UsesClass(JsonNode::class)]
final class CheckReuseTest extends SandboxTestCase
{
    private const string REUSED = '{"result":"pass","failed":[],"reused":true}';

    // Because the audit fixture serves its own advisories, a proxy nobody listens on turns any request to Packagist into a failed test.
    private const array OFFLINE = ['http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9', 'HTTP_PROXY' => 'http://127.0.0.1:9', 'HTTPS_PROXY' => 'http://127.0.0.1:9', 'no_proxy' => '', 'NO_PROXY' => ''];

    public function testASecondCheckOfAnIdenticalTreeThatAsksForReusePrintsAPassingSummaryThatSaysSoAndStartsNoGate(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $raw = $this->emptySandbox()->root.'/raw.json';
        file_put_contents($raw, '{"failed":["tests"],"tests":["SampleTest::testStale"]}');
        $first = $this->check($sandbox);

        // Because each nested check costs the gate suite seconds, the reused pass that asks for a raw report shares this one.
        $second = $sandbox->checkWith([GateSlots::VARIABLE => '1', RawResult::VARIABLE => $raw], '--only=dashes', '--reuse');

        self::assertSame([0, 0], [$first->exitCode(), $second->exitCode()], $first->output().$second->output());
        self::assertTrue($first->passed('dashes'), $first->output());
        self::assertSame([self::REUSED], $second->lines(), $second->output());
        self::assertSame('{"failed":[],"tests":[]}', file_get_contents($raw));
    }

    public function testASecondCheckThatDoesNotAskForReuseRunsEveryGateAgain(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $this->check($sandbox);

        $run = $this->check($sandbox);

        self::assertFileExists($sandbox->root.'/.git/'.PassedTree::RECORD);
        self::assertTrue($run->passed('dashes'), $run->output());
        self::assertStringNotContainsString('"reused"', $run->output());
    }

    public function testACheckAfterAnEditRunsTheGatesAgain(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $this->check($sandbox);
        $sandbox->write('README.md', "edited\n");

        $run = $this->check($sandbox, '--reuse');

        self::assertSame(0, $run->exitCode(), $run->output());
        self::assertTrue($run->passed('dashes'), $run->output());
        self::assertStringNotContainsString('"reused"', $run->output());
    }

    public function testANewFileThatOnlyGitInfoExcludeLeavesOutFailsAsAFreshRunWould(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $sandbox->write('.git/info/exclude', "notes.md\n");
        $this->check($sandbox);
        $sandbox->write('notes.md', "a long dash \u{2014} here\n");

        $run = $this->check($sandbox, '--reuse');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertTrue($run->failed('dashes'), $run->output());
    }

    #[DataProvider('gateInputsWhereTheCheckWrites')]
    public function testAnEditedGateInputWhereTheCheckWritesFailsAsAFreshRunWould(string $ignored, string $path, bool $tracked): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', $ignored);
        // Because the folders above a counted path under var/ count too, the run that first creates the check's folder notes nothing.
        mkdir($sandbox->root.'/'.FullReport::FOLDER, 0o777, true);
        if ($tracked) {
            $sandbox->write($path, "clean\n");
            $sandbox->git('add', '--force', $path);
        }
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();
        $first = $this->check($sandbox);
        $recorded = is_file($sandbox->root.'/.git/'.PassedTree::RECORD);
        $sandbox->write($path, "a long dash \u{2014} here\n");

        $reused = $this->check($sandbox, '--reuse');
        $fresh = $this->check($sandbox);

        self::assertTrue($first->passed('dashes'), $first->output());
        self::assertSame($tracked, $recorded, 'Only a tree that ignores the folder of the check keeps a record.');
        self::assertSame([1, 1], [$reused->exitCode(), $fresh->exitCode()], $reused->output());
        self::assertTrue($reused->failed('dashes'), $reused->output());
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function gateInputsWhereTheCheckWrites(): iterable
    {
        yield 'a tracked file under an ignored var/' => ["/var/\n", 'var/tracked.md', true];
        yield 'an untracked file under a var/ that is not ignored' => ['', 'var/notes.md', false];
        yield 'a tracked file under an ignored .phpunit.cache/' => ["/var/\n/.phpunit.cache/\n", '.phpunit.cache/notes.md', true];
        yield 'a tracked config/reference.php' => ["/var/\n/config/reference.php\n", 'config/reference.php', true];
    }

    public function testAnEditedFileUnderAnIgnoredVarStillReusesThePass(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $this->check($sandbox);
        $sandbox->write('var/cache/notes.md', "a long dash \u{2014} here\n");

        $reused = $this->check($sandbox, '--reuse');
        $fresh = $this->check($sandbox);

        self::assertSame([self::REUSED], $reused->lines(), $reused->output());
        self::assertSame(0, $fresh->exitCode(), $fresh->output());
    }

    // Because the run that creates var/ changes the folder it checks, it notes nothing; the next run of the unchanged tree does.
    public function testTheCheckThatCreatesTheVarFolderNotesNoPassAndTheNextOneDoes(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', "/var/\n");
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();

        $this->check($sandbox);
        $afterTheFirst = is_file($sandbox->root.'/.git/'.PassedTree::RECORD);
        $this->waitForTheNextSecond();
        $this->check($sandbox);

        self::assertFalse($afterTheFirst);
        self::assertFileExists($sandbox->root.'/.git/'.PassedTree::RECORD);
    }

    // Because many links to one folder each count what is behind them, a few hundred files make a tree past the limit of the fingerprint.
    public function testATreeTooLargeForAFingerprintRunsEverySelectedGateAgain(): void
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', "clean\n");
        $sandbox->write('.gitignore', "/var/\n/vendor/\n");
        mkdir($sandbox->root.'/var');
        $sandbox->commitAll('feat: start');
        mkdir($sandbox->root.'/vendor/links', recursive: true);
        for ($number = 0; $number < 330; ++$number) {
            $sandbox->write('vendor/files/'.$number, '');
            $sandbox->symlink('vendor/links/'.$number, '../files');
        }
        $this->waitForTheNextSecond();
        $first = $this->check($sandbox);

        $second = $this->check($sandbox, '--reuse');

        self::assertSame([0, 0], [$first->exitCode(), $second->exitCode()], $first->output().$second->output());
        self::assertTrue($second->passed('dashes'), $second->output());
        self::assertStringNotContainsString('"reused"', $second->output());
        self::assertFileDoesNotExist($sandbox->root.'/.git/'.PassedTree::RECORD);
    }

    public function testAFailedCheckIsNeverReused(): void
    {
        $sandbox = $this->committedSandbox("a long dash \u{2014} here\n");
        $this->check($sandbox);

        $run = $this->check($sandbox, '--reuse');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertTrue($run->failed('dashes'), $run->output());
        self::assertFileDoesNotExist($sandbox->root.'/.git/'.PassedTree::RECORD);
    }

    public function testAReusedPassStillAuditsTheUnchangedLockFileAgainstTheAdvisoriesOfNow(): void
    {
        $advisories = $this->emptySandbox();
        $sandbox = $this->sandboxWith('vulnerable-dependency');
        $sandbox->write('composer.json', (string) json_encode(['name' => 'intakt/fixture', 'version' => '1.0.0', 'repositories' => [['type' => 'composer', 'url' => $advisories->root], ['packagist.org' => false]], 'require' => ['symfony/http-kernel' => '5.4.0']]));
        $advisories->write('packages.json', (string) json_encode(['packages' => [], 'metadata-url' => $advisories->root.'/p2/%package%.json', 'available-packages' => ['symfony/http-kernel'], 'security-advisories' => ['metadata' => true]]));
        $advisory = (string) file_get_contents($sandbox->root.'/advisories/p2/symfony/http-kernel.json');
        $advisories->write('p2/symfony/http-kernel.json', '{"packages": {}, "security-advisories": []}');
        $sandbox->write('.gitignore', "/var/\n");
        mkdir($sandbox->root.'/var');
        $sandbox->startRepository();
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();
        $first = $sandbox->checkWith([GateSlots::VARIABLE => '1', ...self::OFFLINE], '--only=dashes,audit');

        $advisories->write('p2/symfony/http-kernel.json', $advisory);
        $second = $sandbox->checkWith([GateSlots::VARIABLE => '1', ...self::OFFLINE], '--only=dashes,audit', '--reuse');

        self::assertSame(0, $first->exitCode(), $first->output());
        self::assertFileExists($sandbox->root.'/.git/'.PassedTree::RECORD, $first->output());
        self::assertSame(1, $second->exitCode(), $second->output());
        self::assertTrue($second->failed('audit'), $second->output());
        self::assertStringNotContainsString('"gate":"dashes"', $second->output());
        self::assertStringContainsString('"reused":true', $second->output());
    }

    public function testAGitCallOfTheFingerprintThatTimesOutStillRunsTheSelectedGate(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        // Because the clock of Symfony's Process leaps past every timeout while the fingerprint is taken, its first git call times out without any wait.
        $sandbox->write('var/timeout.php', <<<'PHP'
            <?php

            namespace Symfony\Component\Process {
                function microtime(bool $asFloat = false): float|string
                {
                    $leaps = 'checkTimeout' === (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? null) && in_array('taken', array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true);

                    return $leaps ? \microtime(true) + 7200 : \microtime($asFloat);
                }
            }

            namespace {
                require $argv[1].'/vendor/autoload.php';
                var_dump(new Intakt\Gates\TreeFingerprint($argv[2], $argv[2], Intakt\Gates\Options::fromArguments([]), [])->taken());
                exit(new Intakt\Gates\CheckCommand($argv[1])->run(['--root='.$argv[2], '--only=dashes']));
            }
            PHP);

        $run = $sandbox->run('php', $sandbox->root.'/var/timeout.php', dirname(__DIR__, 2), $sandbox->root);

        self::assertSame(0, $run->exitCode, $run->output.$run->errors);
        self::assertStringStartsWith("NULL\n", $run->output);
        self::assertStringContainsString('{"gate":"dashes","ok":true', $run->output);
        self::assertFileDoesNotExist($sandbox->root.'/.git/'.PassedTree::RECORD);
    }

    #[DataProvider('withAndWithoutReuse')]
    public function testASelectionOfNoGatesStartsNoGit(string ...$reuse): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $calls = $this->gitCallsOf($sandbox, '--only=dashes', '--skip=dashes', ...$reuse);

        self::assertSame('', $calls);
    }

    /**
     * @return iterable<string, list<string>>
     */
    public static function withAndWithoutReuse(): iterable
    {
        yield 'without --reuse' => [];
        yield 'with --reuse' => ['--reuse'];
    }

    public function testAJourneysRunTakesNoFingerprintAndKeepsTheRecordOfAnEarlierPass(): void
    {
        $sandbox = $this->sandboxWith('journeys-passing');
        $sandbox->write('.gitignore', "/var/\n");
        $sandbox->startRepository();
        $sandbox->write('.git/'.PassedTree::RECORD, "an earlier pass\n");
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();

        $calls = $this->gitCallsOf($sandbox, '--journeys');

        self::assertStringNotContainsString('ls-files --stage', $calls);
        self::assertSame("an earlier pass\n", file_get_contents($sandbox->root.'/.git/'.PassedTree::RECORD));
    }

    public function testTheJourneysRefuseToReuseAPass(): void
    {
        $run = $this->emptySandbox()->check('--journeys', '--reuse');

        self::assertSame(2, $run->exitCode(), $run->output());
        self::assertStringContainsString('--journeys runs alone, without --fast, --reuse,', $run->output());
    }

    public function testReuseIsOnlyAskedForByItsOwnArgument(): void
    {
        self::assertSame([false, true], [Options::fromArguments(['--fast'])->reuse, Options::fromArguments(['--fast', '--reuse'])->reuse]);
    }

    private function gitCallsOf(Sandbox $sandbox, string ...$arguments): string
    {
        $tools = $this->emptySandbox();
        $tools->write('calls', '');
        $tools->write('git', "#!/bin/sh\necho \"$*\" >> '".$tools->root."/calls'\nexec '".trim((string) shell_exec('command -v git'))."' \"$@\"\n");
        chmod($tools->root.'/git', 0o755);

        $run = $sandbox->checkWith(['PATH' => $tools->root.':'.getenv('PATH'), GateSlots::VARIABLE => '1'], ...array_values($arguments));
        self::assertSame(0, $run->exitCode(), $run->output());

        return (string) file_get_contents($tools->root.'/calls');
    }

    private function committedSandbox(string $readme): Sandbox
    {
        $sandbox = $this->emptySandbox();
        $sandbox->startRepository();
        $sandbox->write('README.md', $readme);
        // Because a pass is kept only by a tree that ignores var/, and only by a run that did not have to create it.
        $sandbox->write('.gitignore', "/var/\n");
        mkdir($sandbox->root.'/var');
        $sandbox->commitAll('feat: start');
        $this->waitForTheNextSecond();

        return $sandbox;
    }

    private function check(Sandbox $sandbox, string ...$arguments): CheckRun
    {
        return $sandbox->checkWith([GateSlots::VARIABLE => '1'], '--only=dashes', ...array_values($arguments));
    }

    // Because a file written in the second a run starts records no pass, the first run starts in the next second.
    private function waitForTheNextSecond(): void
    {
        $clock = new NativeClock();
        $clock->sleep(1.02 - (float) $clock->now()->format('0.u'));
    }
}
