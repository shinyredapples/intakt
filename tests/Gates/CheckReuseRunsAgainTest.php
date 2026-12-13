<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\CheckCommand;
use Intakt\Gates\FoldersOnce;
use Intakt\Gates\GateSlots;
use Intakt\Gates\JsonNode;
use Intakt\Gates\Options;
use Intakt\Gates\PassedTree;
use Intakt\Gates\RawResult;
use Intakt\Gates\TreeFingerprint;
use Intakt\Gates\TreeWalk;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(CheckCommand::class)]
#[CoversClass(Options::class)]
#[UsesClass(FoldersOnce::class)]
#[UsesClass(PassedTree::class)]
#[UsesClass(RawResult::class)]
#[UsesClass(TreeFingerprint::class)]
#[UsesClass(TreeWalk::class)]
#[UsesClass(JsonNode::class)]
final class CheckReuseRunsAgainTest extends CheckReuseTestCase
{
    // Because the audit fixture serves its own advisories, a proxy nobody listens on turns any request to Packagist into a failed test.
    private const array OFFLINE = ['http_proxy' => 'http://127.0.0.1:9', 'https_proxy' => 'http://127.0.0.1:9', 'HTTP_PROXY' => 'http://127.0.0.1:9', 'HTTPS_PROXY' => 'http://127.0.0.1:9', 'no_proxy' => '', 'NO_PROXY' => ''];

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
}
