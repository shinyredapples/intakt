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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

#[CoversClass(CheckCommand::class)]
#[CoversClass(Options::class)]
#[UsesClass(FoldersOnce::class)]
#[UsesClass(PassedTree::class)]
#[UsesClass(RawResult::class)]
#[UsesClass(TreeFingerprint::class)]
#[UsesClass(TreeWalk::class)]
#[UsesClass(JsonNode::class)]
final class CheckReuseTest extends CheckReuseTestCase
{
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

    public function testAFailedCheckIsNeverReused(): void
    {
        $sandbox = $this->committedSandbox("a long dash \u{2014} here\n");
        $this->check($sandbox);

        $run = $this->check($sandbox, '--reuse');

        self::assertSame(1, $run->exitCode(), $run->output());
        self::assertTrue($run->failed('dashes'), $run->output());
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

    public function testAPassOfOneTestPassStandsForNoOther(): void
    {
        $sandbox = $this->committedSandbox("clean\n");
        $fingerprint = static fn (string ...$arguments): ?string => new TreeFingerprint($sandbox->root, $sandbox->root, Options::fromArguments(array_values($arguments)), [])->taken();

        self::assertNotNull($fingerprint());
        self::assertCount(3, array_unique([$fingerprint(), $fingerprint('--tests=sqlite'), $fingerprint('--tests=gates')]));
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
}
