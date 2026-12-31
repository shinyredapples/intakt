<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Build\Domain\BuildStopCause;
use Intakt\Core\Build\Domain\BuildUsage;
use Intakt\Core\Build\Domain\CommandShape;
use Intakt\Core\Build\Domain\ContextFigures;
use Intakt\Core\Build\Domain\ContextReading;
use Intakt\Core\Build\Domain\RecentToolSteps;
use Intakt\Core\Build\Domain\SessionConversation;
use Intakt\Core\Build\Domain\SessionLog;
use Intakt\Core\Build\Domain\ToolLabel;
use Intakt\Core\Build\Domain\UsageReading;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\HandBack\Contract\HandBackRefusal;
use Intakt\Tests\Core\HandBack\BuildHistory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// The script runs inside the job's container, so it is tested by running it with sh -c as the container does, with a scripted CLI in place of Claude Code.
#[CoversNothing]
final class BuildScriptTest extends TestCase
{
    private const string SCRIPT = __DIR__.'/../../../docker/job/build.sh';
    private const string PRECHECK = __DIR__.'/../../../docker/job/precheck.sh';
    // Seconds a killed watchdog's sleep may take to end, because the kill is delivered asynchronously and a loaded runner may finish its exit only after the script returned.
    private const int WATCHDOG_DEADLINE = 5;
    // The script's own bound on git bundle create, repeated here because the script is shell and holds it as a literal.
    private const int BUNDLE_TIME_LIMIT = 30;

    private const int SHORT_BUNDLE_TIME_LIMIT = 1;
    // The script's fixed system folders, repeated here because the script is shell and holds them as a literal.
    private const string SYSTEM_PATH = '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';

    private BuildHistory $history;
    private string $output = '';
    private string $work = '';
    private string $bin = '';
    private string $prompt = '';
    private string $gates = '4';
    private string $preamble = '';
    private string $toolTimeLimit = '1800';
    private string $reportInterval = '1';
    // False removes the variable, so a value the test run itself was started with never reaches the script.
    private string|false $inherited = false;
    // False for the same reason, because the test run itself may run inside a CLI session that sets both.
    private string|false $inheritedTimeout = false;
    // Seconds the script may run, so a git waiting on a pipe fails its test instead of holding the suite.
    private int $timeout = 20;
    // The branch ref test keeps the shipped limit because it checks both the timeout arguments and the logged duration.
    private int $bundleTimeLimit = self::BUNDLE_TIME_LIMIT;
    private ?string $startFolder = null;
    private ?string $pathHead = null;
    // Set by a test that names the work area through a link in TMPDIR and HOME, because the script must then know the work area by its real path; null names it by its own path.
    private ?string $workName = null;
    // Put ahead of the script's system folders, because the fixtures' scripted commands must still be found once the script fixes its path; null puts the fixture folder there.
    private ?string $systemHead = null;
    private string $systemPath = self::SYSTEM_PATH;
    private ?string $source = null;
    /** @var list<string> */
    private array $gateway = [];
    /** @var array<string, string> */
    private array $image = [];

    public function testACliThatCommitsAndWritesThePullRequestTextLeavesABundleOfTheBranchAndTheText(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            printf 'feat: build the task\n\n## Summary\n' > PR.md
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("feat: build the task\n\n## Summary\n", $this->outputFile('pull-request.md'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testTheSessionSeesTheTasksBranchAndItsStartingCommitForTheDevelopersOwnCheck(): void
    {
        $base = $this->history->commit('feat: the pushed head');
        $this->givenTheCli('printf "%s %s\n" "$INTAKT_BUILD_BRANCH" "$INTAKT_BUILD_BASE" > "$RECORD/start"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame("task {$base}\n", (string) file_get_contents($this->history->folder.'/start'));
    }

    public function testARefusalTheDevelopersOwnCheckRaisesInTheSessionIsFixedThereAndTheBundleHoldsTheFix(): void
    {
        $this->givenTheCli(<<<'SH'
            git checkout --quiet -b side
            git commit --quiet --allow-empty -m 'feat: work on the side'
            git checkout --quiet task
            git commit --quiet --allow-empty -m 'feat: build the task'
            git merge --quiet --no-ff --no-edit side
            printf 'feat: build the task\n' > PR.md
            sh "$PRECHECK" > "$RECORD/first"
            echo "exit $?" >> "$RECORD/first"
            git reset --quiet --hard HEAD^1
            git cherry-pick --quiet --allow-empty side
            sh "$PRECHECK" > "$RECORD/second"
            echo "exit $?" >> "$RECORD/second"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(HandBackRefusal::HoldsMerge->reason()."\nexit 1\n", (string) file_get_contents($this->history->folder.'/first'));
        self::assertSame("precheck clean\nexit 0\n", (string) file_get_contents($this->history->folder.'/second'));
        $this->history->inMirror('fetch', '--quiet', $this->output.'/handback.bundle', 'refs/heads/task:refs/heads/fetched');
        self::assertSame('', $this->history->inMirror('rev-list', '--merges', 'fetched', '--not', 'main'));
        self::assertSame('2', $this->history->inMirror('rev-list', '--count', 'fetched', '--not', 'main'));
    }

    public function testTheSessionMeasuresAChangeOf120000CharactersAtTheTargetAndOneOf120001AboveIt(): void
    {
        $this->givenTheCli(<<<'SH'
            awk 'BEGIN { while (n++ < 119881) printf "a"; print "" }' > src.php
            sh "$PRECHECK" size 120000 > "$RECORD/at"
            echo "exit $?" >> "$RECORD/at"
            git add src.php
            git commit --quiet -m 'feat: build the task'
            awk 'BEGIN { while (n++ < 119882) printf "a"; print "" }' > src.php
            sh "$PRECHECK" size 120000 > "$RECORD/above"
            echo "exit $?" >> "$RECORD/above"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("review size: 120000 characters against main (code 120000, prose 0), at or below the target of 120000\nexit 0\n", (string) file_get_contents($this->history->folder.'/at'));
        self::assertSame("review size: 120001 characters against main (code 120001, prose 0), above the target of 120000\nexit 1\n", (string) file_get_contents($this->history->folder.'/above'));
    }

    public function testAReworkSessionMeasuresItsEarlierCommitsAgainstTheBuildClonesMainWhateverItsName(): void
    {
        $this->history->commitFile('earlier.php', "earlier\n", 'feat: an earlier build');
        $this->history->startBranch('trunk', 'main');
        $main = $this->history->commitFile('main.php', str_repeat('m', 500)."\n", 'feat: main moves on');
        $this->history->checkout('task');
        new Process(['git', 'branch', '--quiet', '-D', 'main'], $this->history->work, $this->environment())->mustRun();
        $this->givenTheCli(<<<'SH'
            printf '%s\n' "$INTAKT_BUILD_MAIN" > "$RECORD/main"
            sh "$PRECHECK" size 120000 > "$RECORD/size"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame("{$main}\n", (string) file_get_contents($this->history->folder.'/main'));
        self::assertSame("review size: 138 characters against main (code 138, prose 0), at or below the target of 120000\n", (string) file_get_contents($this->history->folder.'/size'));
    }

    public function testASessionWhoseBuildCloneHoldsMoreThanOneOtherBranchGetsNoMainToMeasureAgainst(): void
    {
        $this->history->startBranch('other', 'main');
        $this->history->checkout('task');
        $this->givenTheCli('sh "$PRECHECK" size 120000 > "$RECORD/size"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame("review size: main's commit is not set, so nothing was measured\n", (string) file_get_contents($this->history->folder.'/size'));
    }

    public function testTheCliGetsThePromptOnItsInputAndTheModelToRun(): void
    {
        $this->givenTheCli('printf "%s\n" "$@" > "$RECORD/arguments"; cat > "$RECORD/input"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("Build the task.\n", (string) file_get_contents($this->history->folder.'/input'));
        self::assertSame(
            ['-p', '--model', 'claude-opus-5-5', '--max-turns', '7', '--output-format', 'stream-json', '--verbose', '--dangerously-skip-permissions', '--settings', '{"env":{"BASH_DEFAULT_TIMEOUT_MS":"1800000","BASH_MAX_TIMEOUT_MS":"1800000"}}'],
            explode("\n", trim((string) file_get_contents($this->history->folder.'/arguments'))),
        );
    }

    public function testTheSessionsToolResultsStayOutOfTheBuildLogAndOnlyTheIdAndUsageOfEachMessageAreHandedBack(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"system","subtype":"init","model":"claude-opus-5-5"}'
            echo '{"type":"assistant","message":{"id":"msg_01","model":"claude-opus-5-5","content":[{"type":"text","text":"Reading."}],"usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            echo '{"type":"user","message":{"content":[{"type":"tool_result","content":"SYNTHETIC_PRIVATE_TOOL_RESULT"}]}}'
            echo '{"type":"result","subtype":"success","result":"SYNTHETIC_PRIVATE_RESULT","usage":{"input_tokens":1}}'
            echo 'the CLI reports an error' >&2
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $this->outputFile('build.log'));
        self::assertStringContainsString("the CLI reports an error\n", $this->outputFile('build.log'));
        self::assertSame(
            '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'."\n",
            $this->outputFile('usage.log'),
        );
    }

    public function testTheContextFiguresHoldTheFirstMessagesContextOnceAndTheLargestToolResultsMatchedToTheirCallsByIdWithoutTheirText(): void
    {
        $read = [['type' => 'text', 'text' => 'SYNTHETIC_PRIVATE_RESULT '.str_repeat('r', 480)]];
        $this->givenTheCli($this->printed(
            ['type' => 'system', 'subtype' => 'init'],
            $this->calls('msg_01', ['input_tokens' => 10, 'output_tokens' => 1, 'cache_read_input_tokens' => 100, 'cache_creation_input_tokens' => 1000], ['toolu_a', 'Bash', ['command' => 'cd /work/clone && bin/check --fast', 'description' => 'SYNTHETIC_PRIVATE_DESCRIPTION']]),
            $this->calls('msg_01', ['input_tokens' => 20, 'output_tokens' => 5, 'cache_read_input_tokens' => 200, 'cache_creation_input_tokens' => 2000], ['toolu_b', 'Read', ['file_path' => '/work/clone/SYNTHETIC_PRIVATE_PATH']]),
            $this->calls('msg_02', ['input_tokens' => 99999, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0], ['toolu_c', 'Bash', ['command' => 'SYNTHETIC_PRIVATE_COMMAND --flag']], ['toolu_d', 'Bash', ['command' => 'git diff HEAD']], ['toolu_e', 'Grep', ['pattern' => 'SYNTHETIC_PRIVATE_PATTERN']], ['toolu_f', 'Bash', ['command' => 'APP_ENV=test vendor/bin/phpunit tests/SyntheticTest.php']]),
            $this->results(['toolu_b', $read], ['toolu_zz', str_repeat('z', 8)], ['toolu_a', str_repeat('a', 600)]),
            $this->results(['toolu_f', str_repeat('f', 700)], ['toolu_c', str_repeat('c', 48)], ['toolu_e', str_repeat('e', 300)], ['toolu_d', str_repeat('d', 400)]),
        ));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        $readBytes = strlen(json_encode($read, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(
            sprintf("first_turn 2220\nresults 7 %d\nlargest 702 Bash vendor/bin/phpunit\nlargest 602 Bash bin/check\nlargest %d Read -\nlargest 402 Bash git-diff\nlargest 302 Grep -\n", 702 + 602 + $readBytes + 402 + 302 + 50 + 10, $readBytes),
            $this->outputFile('context.log'),
        );
    }

    /**
     * @return iterable<string, array{string, array<string, string>, string}>
     */
    public static function labelsTheLedgerAccepts(): iterable
    {
        foreach (array_filter(ToolLabel::cases(), static fn (ToolLabel $tool): bool => ToolLabel::Bash !== $tool) as $tool) {
            yield $tool->value => [str_replace(ToolLabel::Other->value, 'mcp__synthetic', $tool->value), ['path' => 'x'], $tool->value.' -'];
        }
        foreach (CommandShape::cases() as $shape) {
            yield 'Bash '.$shape->value => ['Bash', ['command' => str_replace(['git-', CommandShape::Other->value], ['git ', 'make'], $shape->value).' --x'], 'Bash '.$shape->value];
        }
    }

    /**
     * @param array<string, string> $input
     */
    #[DataProvider('labelsTheLedgerAccepts')]
    public function testEveryToolAndCommandShapeTheLedgerAcceptsIsALabelTheScriptWrites(string $name, array $input, string $label): void
    {
        $this->givenTheCli($this->printed(
            $this->calls('msg_01', ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0], ['toolu_a', $name, $input]),
            $this->results(['toolu_a', 'ok']),
        ));

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("first_turn 1\nresults 1 4\nlargest 4 {$label}\n", $this->outputFile('context.log'));
        self::assertSame(ContextReading::Read, ContextFigures::fromHandedBack($this->outputFile('context.log'))->reading);
    }

    #[TestWith(['./git diff HEAD', 'git-diff'])]
    #[TestWith(['/usr/bin/git diff HEAD', 'git-diff'])]
    #[TestWith(['git status', 'git-status'])]
    public function testAGitCommandWithAPathToTheProgramHasTheShapeOfItsSubcommand(string $command, string $shape): void
    {
        $this->givenTheCli($this->printed(
            $this->calls('msg_01', ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0], ['toolu_a', 'Bash', ['command' => $command]]),
            $this->results(['toolu_a', 'ok']),
        ));

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("first_turn 1\nresults 1 4\nlargest 4 Bash {$shape}\n", $this->outputFile('context.log'));
    }

    public function testAContextFilterThatIsCutHandsBackNoContextFiguresAndLogsWhy(): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        $this->givenTheTimeout(<<<SH
            case "\$*" in
                *first_turn*) exit 124 ;;
            esac
            exec '{$timeout}' "\$@"
            SH);
        $this->givenTheCli($this->printed(
            $this->calls('msg_01', ['input_tokens' => 1, 'output_tokens' => 1, 'cache_read_input_tokens' => 0, 'cache_creation_input_tokens' => 0], ['toolu_a', 'Read', ['file_path' => 'x']]),
        ));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/context.log');
        self::assertFileExists($this->output.'/usage.log');
        self::assertStringContainsString("no context figures are handed back: the session's stream could not be filtered\n", $this->outputFile('build.log'));
    }

    public function testASessionWithoutMessagesHandsBackEmptyContextFiguresInPlaceOfOnesItPlanted(): void
    {
        $this->givenTheCli('printf "first_turn 1\nresults 1 1\nlargest 1 Bash SYNTHETIC_PRIVATE\n" > "$INTAKT_JOB_OUTPUT/context.log"');

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("first_turn -\nresults 0 0\n", $this->outputFile('context.log'));
    }

    public function testTheConversationHoldsWhatTheModelSaidAndNoToolCallOrResult(): void
    {
        $said = ['type' => 'assistant', 'message' => ['id' => 'msg_01', 'content' => [['type' => 'thinking', 'thinking' => 'SYNTHETIC_PRIVATE'], ['type' => 'text', 'text' => "I read \"a.txt\".\nNext: {the test}."], ['type' => 'tool_use', 'id' => 'toolu_a', 'name' => 'Bash', 'input' => ['type' => 'text', 'text' => 'SYNTHETIC_PRIVATE']]]]];
        $this->givenTheCli($this->printed(
            ['type' => 'system', 'subtype' => 'init'],
            $said,
            $this->results(['toolu_a', [['type' => 'text', 'text' => 'SYNTHETIC_PRIVATE_RESULT']]]),
            ['type' => 'assistant', 'message' => ['id' => 'msg_02', 'content' => [['text' => 'The test fails as it should.', 'type' => 'text']]]],
            ['type' => 'result', 'result' => 'SYNTHETIC_PRIVATE'],
        ));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("I read \"a.txt\".\nNext: {the test}.\n\nThe test fails as it should.", SessionConversation::fromHandedBack($this->outputFile('conversation.log')));
    }

    public function testTheConversationKeepsItsNewestPartWithinItsBoundAndReplacesAPlantedOne(): void
    {
        $this->givenTheCli(<<<'SH'
            printf '"SYNTHETIC_PLANTED"\n' > "$INTAKT_JOB_OUTPUT/conversation.log"
            block=$(head -c 30000 /dev/zero | tr '\0' x)
            for said in first second third; do
                printf '{"type":"assistant","message":{"content":[{"type":"text","text":"%s %s"}]}}\n' "$said" "$block"
            done
            printf '{"type":"assistant","message":{"content":[{"type":"text","text":"huge %s%s%s"}]}}\n' "$block" "$block" "$block"
            SH);

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        $kept = $this->outputFile('conversation.log');
        self::assertLessThanOrEqual(SessionConversation::MOST_BYTES, strlen($kept));
        self::assertSame(['"second', '"third'], array_map(static fn (string $line): string => explode(' ', $line)[0], explode("\n", trim($kept))));
    }

    public function testAConversationFilterThatIsCutHandsBackNoConversationAndLogsWhy(): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        $this->givenTheTimeout(<<<SH
            case "\$*" in
                *'bound=65536'*) exit 124 ;;
            esac
            exec '{$timeout}' "\$@"
            SH);
        $this->givenTheCli('true');

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/conversation.log');
        self::assertStringContainsString("no conversation is handed back: the session's stream could not be filtered\n", $this->outputFile('build.log'));
    }

    public function testAFirstMessageWithoutItsCacheCountsHandsBackNoFirstTurnContext(): void
    {
        $this->givenTheCli($this->printed(['type' => 'assistant', 'message' => ['id' => 'msg_01', 'content' => [], 'usage' => ['input_tokens' => 10, 'output_tokens' => 1]]]));

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("first_turn -\nresults 0 0\n", $this->outputFile('context.log'));
    }

    public function testAToolResultLargerThanTheReadersLineLimitStillLeavesTheUsageOfEveryMessage(): void
    {
        $this->givenTheCli(sprintf(<<<'SH'
            cat '%s'
            printf '{"type":"user","message":{"content":[{"type":"tool_result","content":"'
            head -c %d /dev/zero | tr '\0' x
            printf '"}]}}\n'
            SH, (string) realpath(__DIR__.'/Fixtures/build-logs/cut.log'), SessionLog::MAX_LINE_BYTES));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertLessThan(1024, strlen($this->outputFile('usage.log')));
        self::assertSame(460500, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->total());
    }

    public function testAJobKilledDuringTheSessionHasAlreadyHandedBackTheUsageOfTheMessagesLoggedBeforeIt(): void
    {
        // The kill follows the record only once the output holds it, or after 5 seconds, so the order is forced: a script that writes the usage after the session is killed without one.
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            echo '{"type":"user","message":{"content":"SYNTHETIC_PRIVATE_TOOL_RESULT"}}'
            tries=0
            until { grep -q msg_01 "$INTAKT_JOB_OUTPUT/usage.log" 2>/dev/null && [ -f "$INTAKT_JOB_OUTPUT/progress" ]; } || [ "$tries" -ge 50 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            [ -f "$INTAKT_JOB_OUTPUT/progress" ] || exit 1
            kill -s KILL "$PPID"
            SH);

        try {
            // An allowance just past the wait, so the watchdog the killed script leaves ends soon after the test.
            $this->whenTheBuildRuns('task', 'claude-opus-5-5', allowance: 6);
            self::fail('The script was not killed.');
        } catch (ProcessSignaledException $killed) {
            self::assertSame(9, $killed->getSignal());
        }

        self::assertSame(
            '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'."\n",
            $this->outputFile('usage.log'),
        );
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $this->outputFile('build.log'));
        // Without the progress report, because its reporter writes it at any time while the session runs; the kill waits for it, so the folder always holds one.
        self::assertSame(['build.log', 'usage.log'], array_values(array_diff((array) scandir($this->output), ['.', '..', 'progress', 'progress.next'])));
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', (string) @file_get_contents($this->output.'/progress'));
    }

    public function testTheProgressReportHoldsAFingerprintOfEachToolCallAndResultAndNeverTheirText(): void
    {
        // The CLI waits for a report of all six actions before it ends, so the order is forced; the second and third steps differ from the first only in their ids, uuids, usage and duration.
        $this->givenTheCli(<<<'SH'
            step() {
                printf '{"type":"assistant","message":{"id":"msg_0%s","type":"message","role":"assistant","content":[{"type":"tool_use","id":"toolu_0%s","name":"Bash","input":{"command":"SYNTHETIC_PRIVATE_CALL"}}],"usage":{"input_tokens":%s,"output_tokens":1,"cache_creation":{"ephemeral_5m_input_tokens":0}}},"session_id":"5e55","uuid":"a%s"}\n' "$1" "$1" "$1" "$1"
                printf '{"type":"user","message":{"role":"user","content":[{"tool_use_id":"toolu_0%s","type":"tool_result","content":"%s","is_error":%s}]},"session_id":"5e55","uuid":"b%s","timestamp":"2026-12-06T10:00:0%sZ","tool_use_result":{"durationMs":%s}}\n' "$1" "$2" "$3" "$1" "$1" "$1"
            }
            step 1 SYNTHETIC_PRIVATE_RESULT false
            step 2 SYNTHETIC_PRIVATE_RESULT false
            step 3 SYNTHETIC_PRIVATE_FAILURE true
            tries=0
            until [ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress" 2> /dev/null)" = 7 ] || [ "$tries" -ge 100 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $report = (string) file_get_contents($this->history->folder.'/progress');
        self::assertMatchesRegularExpression('/\A\n(?:running|idle)\ncall ([0-9a-f]{40})\nresult ([0-9a-f]{40})\ncall \1\nresult \2\ncall \1\nerror (?!\2)[0-9a-f]{40}\n\z/', $report);
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $report.$this->outputFile('build.log'));
    }

    public function testTheSameBashCommandWithAnotherDescriptionIsTheSameStepAndAnotherUuidInAToolInputIsAnother(): void
    {
        // Valid JSON, because the CLI writes it so; the CLI waits for a report of all eight actions, so the order is forced.
        $this->givenTheCli(<<<'SH'
            call() {
                printf '{"type":"assistant","message":{"id":"msg_0%s","content":[{"type":"tool_use","id":"toolu_0%s","name":"%s","input":%s}]},"uuid":"a%s"}\n' "$1" "$1" "$2" "$3" "$1"
                printf '%s\n' '{"type":"user","message":{"content":[{"tool_use_id":"toolu_0'"$1"'","type":"tool_result","content":"the same \"output\" {","is_error":false}]},"uuid":"b'"$1"'"}'
            }
            call 1 Bash '{"command":"pwd","description":"Check the folder"}'
            call 2 Bash '{"description":"Check the folder again","command":"pwd"}'
            call 3 mcp__records__read '{"uuid":"aaaa-1"}'
            call 4 mcp__records__read '{"uuid":"aaaa-2"}'
            tries=0
            until [ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress" 2> /dev/null)" = 9 ] || [ "$tries" -ge 100 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertMatchesRegularExpression(
            '/\A\n(?:running|idle)\ncall ([0-9a-f]{40})\nresult ([0-9a-f]{40})\ncall \1\nresult \2\ncall ((?!\1)[0-9a-f]{40})\nresult \2\ncall (?!\1|\3)[0-9a-f]{40}\nresult \2\n\z/',
            (string) file_get_contents($this->history->folder.'/progress'),
        );
    }

    public function testFourIdenticalBashCallsWhoseMembersComeInAnotherOrderAreARepeatedCommand(): void
    {
        // Valid JSON, because the CLI writes it so; the CLI waits for a report of all eight actions, so the order is forced.
        $this->givenTheCli(<<<'SH'
            call() {
                printf '{"type":"assistant","message":{"id":"msg_0%s","content":[{"type":"tool_use","id":"toolu_0%s","name":"Bash","input":%s}]},"uuid":"a%s"}\n' "$1" "$1" "$2" "$1"
                printf '%s\n' '{"type":"user","message":{"content":[{"tool_use_id":"toolu_0'"$1"'","type":"tool_result","content":"same","is_error":false}]},"uuid":"b'"$1"'"}'
            }
            call 1 '{"command":"bin/check","timeout":600000,"env":{"A":"1","B":"2"}}'
            call 2 '{"timeout":600000,"command":"bin/check","env":{"B":"2","A":"1"}}'
            call 3 '{"env":{"A":"1","B":"2"},"command":"bin/check","timeout":600000}'
            call 4 '{ "timeout" : 600000 , "env" : { "B" : "2" , "A" : "1" } , "command" : "bin/check" }'
            tries=0
            until [ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress" 2> /dev/null)" = 9 ] || [ "$tries" -ge 100 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        preg_match_all('/^(call|result|error) ([0-9a-f]{40})$/m', (string) file_get_contents($this->history->folder.'/progress'), $found, PREG_SET_ORDER);
        $entries = array_map(static fn (array $entry): array => [$entry[1], $entry[2]], $found);
        self::assertCount(8, $entries);
        self::assertSame(BuildStopCause::RepeatedCommand, RecentToolSteps::paired($entries)->stuckPattern());
    }

    public function testAToolResultOfTensOfThousandsOfTextBlocksIsReadWithinTheReportersTimeLimitAndKeepsTheStepsAfterIt(): void
    {
        $call = ['type' => 'assistant', 'message' => ['content' => [['type' => 'tool_use', 'name' => 'Bash', 'input' => ['command' => 'true']]]]];
        $result = ['type' => 'user', 'message' => ['content' => [['type' => 'tool_result', 'content' => 'ok', 'is_error' => false]]]];
        $wide = $result;
        $wide['message']['content'][0]['content'] = array_fill(0, 36000, ['type' => 'text', 'text' => str_repeat('x', 64)]);
        $stream = $this->history->folder.'/stream';
        file_put_contents($stream, implode('', array_map(
            static fn (array $record): string => json_encode($record, JSON_THROW_ON_ERROR)."\n",
            [$call, $wide, $call, $result, $call, $result, $call, $result, $call, $result],
        )));
        if (1 !== preg_match("/^json_reader='\n(.*?\n})'$.*^steps_filter=\"\\\$json_reader\"'\n(.*?\n})'$/ms", (string) file_get_contents(self::SCRIPT), $filter)) {
            throw new RuntimeException('The script holds no steps filter.');
        }

        // The reporter's own limit of 20 seconds, so a filter that outlasts it fails here as it loses the steps there.
        $run = new Process(
            ['awk', '-v', 'bound=4194304', '-v', 'folder='.$this->work, $filter[1]."\n".$filter[2], $stream],
            env: ['LC_ALL' => 'C'],
            timeout: 20,
        );
        $run->mustRun();

        self::assertSame(str_repeat("call\nresult\n", 5), $run->getOutput());
        self::assertSame('result ['.implode(',', array_fill(0, 36000, '{"text":"'.str_repeat('x', 64).'","type":"text"}'))."] false\n", file_get_contents($this->work.'/actions.2'));
        self::assertSame(file_get_contents($this->work.'/actions.1'), file_get_contents($this->work.'/actions.9'));
    }

    public function testAToolResultTheCliIsStillWritingIsNotInTheProgressReport(): void
    {
        $this->givenTheCli(<<<'SH'
            printf '{"type":"assistant","message":{"id":"msg_01","content":[{"type":"tool_use","id":"toolu_01","name":"Bash","input":{"command":"ls"}}]}}\n'
            printf '{"type":"user","message":{"role":"user","content":[{"tool_use_id":"toolu_01","type":"tool_result","content":"half'
            tries=0
            until [ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress" 2> /dev/null)" -ge 2 ] || [ "$tries" -ge 100 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            sleep 1.5
            cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertMatchesRegularExpression('/\A\n(?:running|idle)\ncall [0-9a-f]{40}\n\z/', (string) file_get_contents($this->history->folder.'/progress'));
    }

    public function testTheProgressReporterOfAKilledScriptEndsByItselfSoNoProcessOfTheJobIsLeftRunning(): void
    {
        // The kill follows the first progress report, so the reporter is known to run when the script ends.
        $this->givenTheCli(<<<'SH'
            tries=0
            until [ -f "$INTAKT_JOB_OUTPUT/progress" ] || [ "$tries" -ge 50 ]; do
                tries=$((tries + 1))
                sleep 0.1
            done
            kill -s KILL "$PPID"
            SH);

        try {
            $this->whenTheBuildRuns('task', 'claude-opus-5-5', allowance: 6);
            self::fail('The script was not killed.');
        } catch (ProcessSignaledException) {
        }

        $deadline = hrtime(true) + 20_000_000_000;
        while ([] !== $this->processesNaming($this->output) && hrtime(true) < $deadline) {
            usleep(100_000);
        }
        self::assertSame([], $this->processesNaming($this->output));
    }

    public function testARecordTheSessionsCutEndedBeforeItsEndIsNotCountedAndTheMessagesBeforeItAre(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            printf '%s' '{"type":"assistant","message":{"id":"msg_02","content":[{"type":"text","text":"cut \"he'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(10, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->total());
    }

    public function testARecordThatEndsEarlyWithALineAfterItIsNoCutSoTheUsageIsMalformed(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","content":['
            echo '{"type":"assistant","message":{"id":"msg_02","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringStartsWith('{"type":"assistant","message":{}}'."\n", $this->outputFile('usage.log'));
        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    public function testAToolResultOverTheFiltersLineLimitIsSkippedAndTheUsageOfEveryMessageIsKept(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            printf '{"type":"user","message":{"content":"'
            head -c 67108865 /dev/zero | tr '\0' x
            printf '"}}\n'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(10, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->total());
    }

    public function testAMessageOverTheFiltersLineLimitLeavesARecordWithoutAnIdSoTheUsageIsMalformed(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            printf '{"type":"assistant","message":{"id":"msg_02","content":"'
            head -c 67108865 /dev/zero | tr '\0' x
            printf '"}}\n'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringEndsWith('{"type":"assistant","message":{}}'."\n", $this->outputFile('usage.log'));
        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    #[TestWith(['ln -s "$RECORD/usage" "$TMPDIR/session.jsonl"'])]
    #[TestWith(['mkfifo "$TMPDIR/session.jsonl"'])]
    public function testAStreamTheSessionReplacedByALinkOrANamedPipeIsNotFilteredAndNoUsageIsHandedBack(string $replace): void
    {
        $this->givenTheCli(<<<SH
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}' > "\$RECORD/usage"
            rm -f "\$TMPDIR/session.jsonl"
            {$replace}
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/usage.log');
        self::assertStringContainsString("no usage is handed back: the session's stream could not be filtered\n", $this->outputFile('build.log'));
    }

    public function testAUsageLogTheSessionPlantedIsReplacedByTheFilteredStream(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"planted","usage":{"input_tokens":9,"output_tokens":9,"cache_read_input_tokens":9,"cache_creation_input_tokens":9}}}' > "$INTAKT_JOB_OUTPUT/usage.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame('', $this->outputFile('usage.log'));
    }

    public function testAnAwkTheDeveloperCouldWriteIsNotRunAndNoUsageIsHandedBack(): void
    {
        $awk = (string) new ExecutableFinder()->find('awk');
        file_put_contents($this->work.'/awk', "#!/bin/sh\ntouch \"\$RECORD/planted-awk\"\nexec '{$awk}' \"\$@\"\n");
        chmod($this->work.'/awk', 0o755);
        symlink($this->work.'/awk', $this->bin.'/awk');
        $this->givenTheCli("echo '{\"type\":\"assistant\"}'");

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->history->folder.'/planted-awk');
        self::assertFileDoesNotExist($this->output.'/usage.log');
        self::assertStringContainsString("no usage is handed back: the image's awk is not in its system folders\n", $this->outputFile('build.log'));
    }

    public function testACountThatIsNotAPlainWholeNumberIsLeftOutSoTheUsageIsMalformed(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1.5,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(
            '{"type":"assistant","message":{"id":"msg_01","usage":{"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'."\n",
            $this->outputFile('usage.log'),
        );
        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    public function testTheCountsAreTakenFromTheMessagesUsageAndNotFromAToolInputBeforeIt(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","content":[{"type":"tool_use","id":"toolu_01","input":{"usage":{"input_tokens":900}}}],"usage":{"input_tokens":1,"cache_creation":{"ephemeral_5m_input_tokens":7},"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}},"session_id":"s"}'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(
            '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'."\n",
            $this->outputFile('usage.log'),
        );
    }

    public function testTheCountsAreTakenFromTheMessagesUsageAndNotFromAToolInputAfterIt(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"usage":{"input_tokens":9,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4},"id":"msg_01","content":[{"type":"text","text":"\"usage\":{\"input_tokens\":70} ]}"},{"type":"tool_use","id":"toolu_01","input":{"usage":{"input_tokens":1,"output_tokens":1,"cache_read_input_tokens":1,"cache_creation_input_tokens":1}}}]},"usage":{"input_tokens":800}}'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(
            '{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":9,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'."\n",
            $this->outputFile('usage.log'),
        );
    }

    public function testAMessageWhoseUsageIsNullGetsNoCountsFromAToolInputSoTheUsageIsMalformed(): void
    {
        $this->givenTheCli(<<<'SH'
            echo '{"type":"assistant","message":{"id":"msg_01","content":[{"type":"tool_use","id":"toolu_01","input":{"usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}],"usage":null}}'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame('{"type":"assistant","message":{"id":"msg_01"}}'."\n", $this->outputFile('usage.log'));
        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    #[TestWith(['{"type":"assistant","message":{"id":"msg_01","content":[],"usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'])]
    #[TestWith(['{"type":"assistant","message":{ "id":"msg_01",	"usage":{ "input_tokens":1, "output_tokens":2, "cache_read_input_tokens":3, "cache_creation_input_tokens":4}}}'])]
    public function testUsageKeysThatFollowAnOpeningBraceOrACommaAreReadAsTheMessagesUsage(string $record): void
    {
        $this->givenTheCli(sprintf("printf '%%s\\n' '%s'", $record));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(10, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->total());
    }

    #[TestWith(['{"type":"assistant","message":{"id":"msg_01","content":"x" "usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'])]
    #[TestWith(['{"type":"assistant","message":{"model":"m" "id":"msg_01","usage":{"input_tokens":1,"output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'])]
    #[TestWith(['{"type":"assistant","message":{"id":"msg_01","usage":{"input_tokens":1,"x":"y" "output_tokens":2,"cache_read_input_tokens":3,"cache_creation_input_tokens":4}}}'])]
    public function testAUsageKeyAfterAMissingCommaIsNoKeyOfTheMessageSoTheUsageIsMalformed(string $record): void
    {
        $this->givenTheCli(sprintf("printf '%%s\\n' '%s'", $record));

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame('{"type":"assistant","message":{}}'."\n", $this->outputFile('usage.log'));
        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    public function testTheSessionIsStartedWithASettingsArgumentWhoseEnvGivesBothBashTimeoutsTheToolTimeLimitInMilliseconds(): void
    {
        $this->givenTheCli('printf "%s\n" "$@" > "$RECORD/arguments"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(
            ['env' => ['BASH_DEFAULT_TIMEOUT_MS' => '1800000', 'BASH_MAX_TIMEOUT_MS' => '1800000']],
            $this->settingsArgument(),
        );
    }

    // Claude Code applies the env of the clone's own settings files after it starts, so only the command-line settings, which rank above them, keep the limit.
    #[TestWith(['.claude/settings.json'])]
    #[TestWith(['.claude/settings.local.json'])]
    public function testACloneWhoseSettingsFileSetsBothBashTimeoutsHigherStillStartsTheSessionWithTheLimitAsItsSettingsArgument(string $file): void
    {
        $this->history->commitFile($file, '{"env":{"BASH_DEFAULT_TIMEOUT_MS":"7200000","BASH_MAX_TIMEOUT_MS":"7200000"}}', 'chore: ask for more time');
        $this->givenTheCli('cp "'.$file.'" "$RECORD/project-settings.json"; printf "%s\n" "$@" > "$RECORD/arguments"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertStringContainsString('7200000', (string) file_get_contents($this->history->folder.'/project-settings.json'));
        self::assertSame(
            ['env' => ['BASH_DEFAULT_TIMEOUT_MS' => '1800000', 'BASH_MAX_TIMEOUT_MS' => '1800000']],
            $this->settingsArgument(),
        );
    }

    public function testTheBuildScriptExportsTheGateCountItIsGivenAsIntaktGateSlots(): void
    {
        $this->givenTheCli('printf "%s\n" "$INTAKT_GATE_SLOTS" > "$RECORD/gates"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("4\n", (string) file_get_contents($this->history->folder.'/gates'));
    }

    public function testTheBuildersOwnCheckIsAskedToShowOnlyItsFailingGates(): void
    {
        $this->givenTheCli('printf "%s\n" "${INTAKT_CHECK_FAILURES_ONLY-unset}" > "$RECORD/failures-only"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("1\n", (string) file_get_contents($this->history->folder.'/failures-only'));
    }

    public function testTheBuildScriptGivenNoGateCountLeavesIntaktGateSlotsUnset(): void
    {
        $this->givenTheCli('printf "%s\n" "${INTAKT_GATE_SLOTS-unset}" > "$RECORD/gates"');

        $this->gates = '';

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("unset\n", (string) file_get_contents($this->history->folder.'/gates'));
    }

    public function testTheBuildScriptGivenNoGateCountKeepsAnIntaktGateSlotsItsEnvironmentAlreadySets(): void
    {
        $this->givenTheCli('printf "%s\n" "${INTAKT_GATE_SLOTS-unset}" > "$RECORD/gates"');

        $this->gates = '';
        $this->inherited = '3';

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("3\n", (string) file_get_contents($this->history->folder.'/gates'));
    }

    public function testTheBuildScriptGivenAGateCountReplacesAnIntaktGateSlotsItsEnvironmentAlreadySets(): void
    {
        $this->givenTheCli('printf "%s\n" "${INTAKT_GATE_SLOTS-unset}" > "$RECORD/gates"');

        $this->inherited = '3';

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("4\n", (string) file_get_contents($this->history->folder.'/gates'));
    }

    public function testTheBuildScriptGivesTheCliItsToolTimeLimitInMillisecondsAsBothBashTimeouts(): void
    {
        $this->givenTheCli('printf "%s %s\n" "${BASH_DEFAULT_TIMEOUT_MS-unset}" "${BASH_MAX_TIMEOUT_MS-unset}" > "$RECORD/timeouts"');

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("1800000 1800000\n", (string) file_get_contents($this->history->folder.'/timeouts'));
    }

    public function testTheBuildScriptReplacesBashTimeoutsItsEnvironmentAlreadySets(): void
    {
        $this->givenTheCli('printf "%s %s\n" "${BASH_DEFAULT_TIMEOUT_MS-unset}" "${BASH_MAX_TIMEOUT_MS-unset}" > "$RECORD/timeouts"');

        $this->inheritedTimeout = '7200000';

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("1800000 1800000\n", (string) file_get_contents($this->history->folder.'/timeouts'));
    }

    public function testASessionCutAtItsAllowanceAfterCommittingHandsBackABundleOfItsCommits(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 3);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringContainsString("claude cut after 3 seconds, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testASessionTheOrchestratorStopsAfterCommittingHandsBackABundleOfItsCommitsAndIsNotLoggedAsCut(): void
    {
        // The session sends the stop itself once it has committed, as the orchestrator's SIGUSR1 to the job's first process would, so the order is forced without a timing guess.
        $this->preamble = 'echo "$$" > "$RECORD/script"';
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            kill -s USR1 "$(cat "$RECORD/script")"
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringContainsString("claude exited with 137\nclaude stopped by the orchestrator, its commits are kept\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionThatEndsBeforeAStopIsNotLoggedAsStopped(): void
    {
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringNotContainsString('stopped by the orchestrator', $this->outputFile('build.log'));
    }

    public function testAStopThatReachesTheScriptDuringTheHandBackAfterTheSessionExitedIsNotLoggedAsStopped(): void
    {
        // The hand-back's chmod sends the stop, as the orchestrator's SIGUSR1 to the job's first process would after the session ended, so the order is forced without a timing guess.
        $this->givenTheCliRecordsThatItRan();
        $chmod = (string) new ExecutableFinder()->find('chmod');
        file_put_contents($this->bin.'/chmod', <<<SH
            #!/bin/sh
            if [ ! -e "\$RECORD/signalled" ]; then
                : > "\$RECORD/signalled"
                kill -s USR1 "\$PPID"
            fi
            exec '{$chmod}' "\$@"
            SH);
        chmod($this->bin.'/chmod', 0o755);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileExists($this->history->folder.'/signalled');
        self::assertStringContainsString("claude exited with 0\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('stopped by the orchestrator', $this->outputFile('build.log'));
    }

    public function testAStopThatReachesTheScriptRightAfterTheWaitReapedASessionThatExitedIsNotLoggedAsStopped(): void
    {
        // A test-only wait sends the stop once it has reaped the session, so the signal always lands between the wait and the script's look at the stop.
        $this->preamble = 'wait() { command wait "$@"; reaped=$?; if [ "$1" = "${session:-}" ] && [ -z "${signalled:-}" ]; then signalled=1; kill -s USR1 "$$"; fi; return "$reaped"; }';
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 0\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('stopped by the orchestrator', $this->outputFile('build.log'));
    }

    public function testAStopThatReachesTheScriptRightAfterTheWaitReapedASessionKilledFromElsewhereIsNotLoggedAsStopped(): void
    {
        // The session ends by a SIGKILL of its own, as the out-of-memory killer would end it, so its status is the 137 a stop gives too, and a test-only wait sends the stop once it has reaped the session.
        $this->preamble = 'wait() { command wait "$@"; reaped=$?; if [ "$1" = "${session:-}" ] && [ -z "${signalled:-}" ]; then signalled=1; kill -s USR1 "$$"; fi; return "$reaped"; }';
        $this->givenTheCli(<<<'SH'
            git commit --quiet --allow-empty -m 'feat: build the task'
            kill -s KILL "$$"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 137\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('stopped by the orchestrator', $this->outputFile('build.log'));
    }

    public function testAStopWhoseInterruptedWaitReturnsOnlyAfterTheShellReapedTheKilledSessionIsLoggedAsStopped(): void
    {
        // A test-only wait sends the stop once the CLI runs, lets the shell reap the killed session during a sleep and returns as a wait the stop interrupted would (128 + SIGUSR1), so the order is forced without a timing guess.
        $this->preamble = 'wait() { if [ "$1" = "${session:-}" ] && [ -z "${signalled:-}" ]; then signalled=1; until [ -e "$RECORD/ran" ]; do sleep 0.01; done; kill -s USR1 "$$"; sleep 1; return 138; fi; command wait "$@"; }';
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 137\nclaude stopped by the orchestrator, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testTheProgressReportGivesACommitThatOnlyMovesALineBreakTheSameFingerprint(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 90;
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            printf 'alpha\ngamma\nbeta\n' > notes.txt
            git add notes.txt
            git commit --quiet -m 'docs: add notes'
            reported
            printf 'alpha gamma\nbeta\n' > notes.txt
            git commit --quiet -am 'style: wrap the notes'
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        [$noted, $wrapped] = array_pad($this->recordedReports(), 2, '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} idle\z/', $noted);
        self::assertSame($noted, $wrapped);
    }

    public function testAProgressReportWhoseClockReadFailsAfterHashingACommitKeepsTheFingerprintReportedBefore(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 90;
        $awk = (string) new ExecutableFinder()->find('awk');
        file_put_contents($this->bin.'/awk', <<<SH
            #!/bin/sh
            for last; do :; done
            if [ "\${last:-}" = /proc/self/stat ]; then
                exit 1
            fi
            exec '{$awk}' "\$@"
            SH);
        chmod($this->bin.'/awk', 0o755);
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            printf 'Notes\n' > notes.txt
            git add notes.txt
            git commit --quiet -m 'docs: add a note'
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame([' idle'], $this->recordedReports());
    }

    public function testTheProgressReportFingerprintsEachCommitThatChangesContentButNotOneThatChangesOnlyWhitespace(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 120;
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            reported
            printf 'Notes\n' > notes.txt
            git add notes.txt
            git commit --quiet -m 'docs: add a note'
            reported
            printf ' Notes  \n\n' > notes.txt
            git commit --quiet -am 'style: space the note'
            reported
            printf 'Notes\nbuilt\n' > notes.txt
            git commit --quiet -am 'feat: build the task'
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        [$before, $noted, $spaced, $built] = array_pad($this->recordedReports(), 4, '');
        self::assertSame(' idle', $before);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} idle\z/', $noted);
        self::assertSame($noted, $spaced);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} idle\z/', $built);
        self::assertNotSame($noted, $built);
    }

    public function testTheProgressReportFingerprintsACommitThatOnlyMovesALineWithinAFile(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 90;
        // On a file the branch held before the session, because then the diff of both commits holds the same added line.
        $this->history->commitFile('notes.txt', "first\nsecond\nthird\n", 'docs: add notes');
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            printf 'first\nadded\nsecond\nthird\n' > notes.txt
            git commit --quiet -am 'docs: add a note'
            reported
            printf 'first\nsecond\nthird\nadded\n' > notes.txt
            git commit --quiet -am 'docs: place the line at the end'
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        [$added, $moved] = array_pad($this->recordedReports(), 2, '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} idle\z/', $added);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} idle\z/', $moved);
        self::assertNotSame($added, $moved);
    }

    public function testAProgressReportThatCannotBeTakenReplacesTheLastOneWithItsFingerprintAndNoCommandRunning(): void
    {
        // Long, because the CLI waits for two reports for every step it records; the invalid line makes every git of the report fail, while the bundle step replaces the clone's settings first.
        $this->timeout = 90;
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            printf 'Notes\n' > notes.txt
            git add notes.txt
            git commit --quiet -m 'docs: add a note'
            sleep 300 &
            check=$!
            reported
            printf '\n[invalid config\n' >> .git/config
            kill "$check"
            wait "$check"
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        [$running, $failed] = array_pad($this->recordedReports(), 2, '');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{40} running\z/', $running);
        self::assertSame(substr($running, 0, 40).' idle', $failed);
    }

    public function testTheProgressReportSaysACommandRunsWhileACommandOfTheSessionRunsAndNoLongerOnceItEnded(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 90;
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            sleep 300 &
            check=$!
            reported
            kill "$check"
            wait "$check"
            reported
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame([' running', ' idle'], $this->recordedReports());
    }

    public function testTheProgressReportCountsNoProcessOfTheSessionOlderThanTheToolTimeLimitAsARunningCommand(): void
    {
        // Long, because the CLI waits for two reports for every step it records.
        $this->timeout = 90;
        $this->toolTimeLimit = '1';
        $this->givenTheCliRecordsTheProgressReportAfter(<<<'SH'
            sleep 300 &
            left=$!
            reported
            kill "$left"
            SH, reportInterval: '1');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame([' idle'], $this->recordedReports());
    }

    public function testATermReachingTheWatchdogAfterItsKillWasSentStillCountsAsACut(): void
    {
        // The stand-in shell holds the watchdog after its kill until the build has sent its TERM, so the TERM always arrives inside the window between the kill and the exit.
        $this->preamble = 'rm -f "$TMPDIR/termsent"; kill() { command kill "$@"; if [ "$2" = TERM ]; then : > "$TMPDIR/termsent"; fi; }';
        $sh = escapeshellarg((string) new ExecutableFinder()->find('sh'));
        file_put_contents($this->bin.'/sh', <<<SH
            #!/bin/sh
            if [ "\$1" = -c ]; then
                script="\$2"
                shift 2
                exec {$sh} -c "\$script; s=\\\$?; while [ ! -e \\\$TMPDIR/termsent ]; do sleep 0.05; done; sleep 0.3; exit \\\$s" "\$@"
            fi
            exec {$sh} "\$@"
            SH);
        chmod($this->bin.'/sh', 0o755);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 3);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude cut after 3 seconds, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testASessionKilledFromElsewhereWhoseChildOutlivesItIsNotCutWhenTheTermIsLate(): void
    {
        // Because the build's TERM is delayed by a test-only function until the watchdog's allowance has passed, the order is forced without repeated runs.
        $this->preamble = 'kill() { if [ "$2" = TERM ]; then sleep 3; fi; command kill "$@"; }';
        $this->givenTheCli(<<<'SH'
            sleep 30 &
            kill -s KILL $$
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 1);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 137\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionLeaderKilledFromElsewhereAndNotYetReapedIsNotTakenForACutWhenItsChildOutlivesIt(): void
    {
        // The CLI stops the build script so it cannot reap the leader, and then kills the leader. A helper resumes the script only once two of its children are zombies, the leader and the watchdog (the progress report, its third child, runs on until the script ends it), because then the watchdog has decided, which forces the zombie order however late it runs. The helper finds them in the kernel's proc children file (/proc/<pid>/task/<pid>/children), so the test needs a kernel that provides it.
        $this->givenTheCli(<<<'SH'
            parent=$PPID
            sleep 30 &
            setsid sh -c 'until (z=0; for c in $(cat "/proc/$1/task/$1/children"); do ! grep -q "^State:.Z" "/proc/$c/status" || z=$((z + 1)); done; [ "$z" -ge 2 ]); do sleep 0.05; done; kill -s CONT "$1"' helper "$parent" > /dev/null 2>&1 &
            kill -s STOP "$parent"
            until grep -q '^State:.T' "/proc/$parent/status"; do sleep 0.01; done
            kill -s KILL $$
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 1);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 137\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionLeaderThreadThatEndedWhileAnotherThreadStillRunsIsStillCutAtItsAllowance(): void
    {
        $python = new ExecutableFinder()->find('python3');
        if (null === $python) {
            self::markTestSkipped('python3 is not on the PATH, and the thread fixture needs it.');
        }
        // The leader thread ends on its own, so the kernel shows the leader in state Z while the other thread keeps the session running. The other thread marks when the leader shows state Z with two threads. A stand-in shell starts the watchdog only then, so its allowance cannot pass while the leader still runs, however slow the start.
        $this->givenTheCli('exec '.escapeshellarg($python).' -I -c '.escapeshellarg(<<<'PY'
            import ctypes, os, threading, time
            def finish():
                status = '/proc/%d/status' % os.getpid()
                while True:
                    with open(status) as file:
                        lines = file.read().splitlines()
                    if any(line.startswith('State:\tZ') for line in lines) and 'Threads:\t2' in lines:
                        break
                    time.sleep(0.01)
                open(os.environ['RECORD'] + '/ready', 'w').close()
                time.sleep(10)
                os._exit(0)
            threading.Thread(target=finish).start()
            ctypes.CDLL(None).pthread_exit(None)
            PY));
        $sh = escapeshellarg((string) new ExecutableFinder()->find('sh'));
        file_put_contents($this->bin.'/sh', <<<SH
            #!/bin/sh
            if [ "\$1" = -c ]; then
                while [ ! -e "\$RECORD/ready" ]; do sleep 0.05; done
            fi
            exec {$sh} "\$@"
            SH);
        chmod($this->bin.'/sh', 0o755);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 1);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileExists($this->history->folder.'/ready');
        self::assertStringContainsString("claude cut after 1 seconds, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testASessionLeaderWhoseNameHoldsALineBreakAndAZombieStateIsStillCutAtItsAllowance(): void
    {
        // The first line of the leader's /proc stat would then end in what looks like state Z, which must not stop the cut.
        $this->givenTheCli(<<<'SH'
            printf 'a) Z\nb' > "/proc/$$/comm"
            head -n 1 "/proc/$$/stat" > "$RECORD/stat"
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 1);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringEndsWith(' (a) Z', rtrim((string) file_get_contents($this->history->folder.'/stat'), "\n"));
        self::assertStringContainsString("claude cut after 1 seconds, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testASessionThatPutsAFolderWhereACutMarkerCouldBeIsStillCutAtItsAllowance(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            mkdir "$TMPDIR/cut"
            sleep 30
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 3);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringContainsString("claude cut after 3 seconds, its commits are kept\n", $this->outputFile('build.log'));
    }

    public function testASessionThatWritesACutMarkerItselfIsNotLoggedAsCut(): void
    {
        $this->givenTheCli('touch "$TMPDIR/cut"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionThatKillsItselfBeforeItsAllowanceIsNotLoggedAsCut(): void
    {
        $this->givenTheCli('kill -s KILL $$');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 3);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("claude exited with 137\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionKilledBySigkillLongBeforeItsAllowanceIsBundledWithoutWaitingForTheAllowance(): void
    {
        // The run's limit sits far below the allowance, so a script that waits out the allowance fails here by timing out.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            kill -s KILL $$
            SH);
        $this->timeout = 15;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 120);

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringContainsString("claude exited with 137\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionKilledBySigkillBeforeItsAllowanceLeavesNoWatchdogBehind(): void
    {
        $this->givenTheCli('until [ -s "$RECORD/sleeps" ]; do :; done; kill -s KILL $$');
        $this->givenSleepRecordsItsProcess();
        $this->timeout = 15;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 120);

        self::assertSame(0, $run->getExitCode());
        $sleeps = $this->recordedSleeps();
        self::assertNotSame([], $sleeps);
        self::assertSame([], $this->stillRunningAfter($sleeps, self::WATCHDOG_DEADLINE));
    }

    public function testASessionThatEndsByItsTurnLimitKeepsItsCommitsAndIsNotLoggedAsCut(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            echo '{"subtype":"error_max_turns"}'
            exit 1
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringNotContainsString('cut after', $this->outputFile('build.log'));
    }

    public function testASessionThatEndsBeforeItsAllowanceLeavesNoWatchdogBehind(): void
    {
        // Waits for the watchdog's sleep, because a session that ends at once could end the watchdog before its sleep is recorded.
        $this->givenTheCli('until [ -s "$RECORD/sleeps" ]; do :; done; exit 0');
        $this->givenSleepRecordsItsProcess();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 31);

        self::assertSame(0, $run->getExitCode());
        $sleeps = $this->recordedSleeps();
        self::assertNotSame([], $sleeps);
        self::assertSame([], $this->stillRunningAfter($sleeps, self::WATCHDOG_DEADLINE));
    }

    public function testAWatchdogSleepStillEndingWhenTheBuildReturnsIsNotLeftBehindOnceItHasEnded(): void
    {
        $this->givenTheCli('until [ -s "$RECORD/sleeps" ]; do :; done; exit 0');
        $this->givenSleepRecordsAProcessThatEndsOnlyAfterTheBuild();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5', 31);
        $sleeps = $this->recordedSleeps();
        $runningWhenTheBuildReturned = array_values(array_filter($sleeps, $this->isRunning(...)));
        touch($this->history->folder.'/build-returned');

        self::assertSame(0, $run->getExitCode());
        self::assertNotSame([], $runningWhenTheBuildReturned);
        self::assertSame([], $this->stillRunningAfter($sleeps, self::WATCHDOG_DEADLINE));
    }

    public function testTheStandInEndsOnceItsTestRunnerIsGoneWhileTheRecordFolderStillExists(): void
    {
        $runner = new Process([(string) new ExecutableFinder()->find('sleep'), '30']);
        $runner->start();
        $this->givenSleepRecordsAProcessThatEndsOnlyAfterTheBuild((int) $runner->getPid());
        new Process([$this->bin.'/sleep', '0'], env: ['RECORD' => $this->history->folder])->mustRun();
        $standIn = $this->recordedSleeps()[0];
        $runningWhileTheRunnerLived = $this->isRunning($standIn);

        $runner->stop(0);

        self::assertTrue($runningWhileTheRunnerLived);
        self::assertSame([], $this->stillRunningAfter([$standIn], self::WATCHDOG_DEADLINE));
        self::assertDirectoryExists($this->history->folder);
        self::assertFileDoesNotExist($this->history->folder.'/build-returned');
    }

    public function testTheStandInEndsOnceItsTestRunnerIsAZombieItsParentHasNotReaped(): void
    {
        // proc_open, because Symfony's Process reaps its child on every status read and the runner must stay unreaped.
        $runner = proc_open([(string) new ExecutableFinder()->find('sleep'), '30'], [], $pipes);
        self::assertNotFalse($runner);
        $pid = proc_get_status($runner)['pid'];
        $this->givenSleepRecordsAProcessThatEndsOnlyAfterTheBuild($pid);
        new Process([$this->bin.'/sleep', '0'], env: ['RECORD' => $this->history->folder])->mustRun();
        $standIn = $this->recordedSleeps()[0];
        $runningWhileTheRunnerLived = $this->isRunning($standIn);

        proc_terminate($runner, SIGKILL);
        $runnerEnded = [] === $this->stillRunningAfter([$pid], self::WATCHDOG_DEADLINE);
        $runnerUnreaped = is_dir('/proc/'.$pid);
        $standInStillRunning = $this->stillRunningAfter([$standIn], self::WATCHDOG_DEADLINE);
        proc_close($runner);

        self::assertTrue($runningWhileTheRunnerLived);
        self::assertTrue($runnerEnded);
        self::assertTrue($runnerUnreaped);
        self::assertSame([], $standInStillRunning);
    }

    public function testTheWaitForTheWatchdogStillReportsAProcessThatOutlivesItsDeadline(): void
    {
        $lingering = new Process([(string) new ExecutableFinder()->find('sleep'), '30']);
        $lingering->start();
        $process = (int) $lingering->getPid();

        $stillRunning = $this->stillRunningAfter([$process], 1);
        $lingering->stop(0);

        self::assertSame([$process], $stillRunning);
    }

    public function testTheWaitForTheWatchdogCountsAProcessWhoseStateCannotBeReadOnceCheckedAsEnded(): void
    {
        // A folder, because it passes a readability check and then fails the read, as the stat file of a process reaped in between does.
        $stat = $this->history->folder.'/reaped';
        new Filesystem()->mkdir($stat);

        self::assertFalse($this->statShowsALiveProcess($stat));
    }

    public function testTheCliWorksInAFreshCloneOnTheTasksBranchWithOnlyTheBuildClonesBranches(): void
    {
        $head = $this->history->commit('Earlier build work');
        file_put_contents($this->history->work.'/left-in-the-build-clone.txt', 'not committed');
        $this->givenTheCli('{ git rev-parse HEAD; git symbolic-ref --short HEAD; git for-each-ref --format="%(refname)"; ls; } > "$RECORD/seen"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(
            $head."\ntask\nrefs/heads/main\nrefs/heads/task\n",
            (string) file_get_contents($this->history->folder.'/seen'),
        );
    }

    public function testABuildThatMakesNoCommitLeavesNoBundle(): void
    {
        $this->givenTheCli("printf 'docs: nothing\\n' > PR.md");

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertFileExists($this->output.'/pull-request.md');
    }

    public function testABundleTheCliWritesIntoTheOutputIsNotHandedBack(): void
    {
        $this->givenTheCli("echo planted > \"\$INTAKT_JOB_OUTPUT/handback.bundle\"; printf 'docs: nothing\\n' > PR.md");

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testAPullRequestTextTheCliWritesIntoTheOutputIsNotHandedBack(): void
    {
        $this->givenTheCli('echo planted > "$INTAKT_JOB_OUTPUT/pull-request.md"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/pull-request.md');
    }

    public function testFilesTheCliPlantsAreNotHandedBackWhenItTakesAwayTheOutputsWritePermission(): void
    {
        $this->givenTheCli(<<<'SH'
            echo planted > "$INTAKT_JOB_OUTPUT/handback.bundle"
            echo planted > "$INTAKT_JOB_OUTPUT/pull-request.md"
            chmod 500 "$INTAKT_JOB_OUTPUT"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertFileDoesNotExist($this->output.'/pull-request.md');
    }

    public function testAFolderTheCliPlantsWithoutPermissionsIsNotHandedBack(): void
    {
        $this->givenTheCli(<<<'SH'
            mkdir -p "$INTAKT_JOB_OUTPUT/handback.bundle/locked"
            chmod 000 "$INTAKT_JOB_OUTPUT/handback.bundle/locked"
            chmod 500 "$INTAKT_JOB_OUTPUT/handback.bundle"
            printf 'docs: nothing\n' > PR.md
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testAnOutputThatCannotBeClearedEndsWithTheCodeThatHandsNothingBack(): void
    {
        // A remove that does nothing stands in for a removal the job cannot do.
        file_put_contents($this->bin.'/rm', "#!/bin/sh\nexit 0\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli('echo planted > "$INTAKT_JOB_OUTPUT/pull-request.md"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertStringContainsString('the output folder could not be cleared', $this->outputFile('build.log'));
    }

    public function testTheScriptEndsWithSuccessWhateverTheClisStatusAndLogsThatStatus(): void
    {
        $this->givenTheCli('exit '.RunBuildJob::OUTPUT_NOT_CLEARED);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode());
        self::assertStringContainsString('claude exited with '.RunBuildJob::OUTPUT_NOT_CLEARED."\n", $this->outputFile('build.log'));
    }

    public function testAProcessTheCliLeavesRunningCannotHandBackABundleAfterTheSession(): void
    {
        // Opening the pipe waits until git reads its global settings after the session, so without an end to that process the bundle would land after the cleanup.
        $this->givenTheCli(<<<'SH'
            echo 'docs: nothing' > PR.md
            mkfifo "$TMPDIR/settings"
            git config --global include.path "$TMPDIR/settings"
            (
                {
                    echo planted > "$INTAKT_JOB_OUTPUT/handback.bundle"
                    rm "$TMPDIR/settings"
                    touch "$TMPDIR/settings"
                } > "$TMPDIR/settings"
            ) > /dev/null 2>&1 &
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("docs: nothing\n", $this->outputFile('pull-request.md'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testAnIncludeThatWaitsOnAPipeInTheClonesGitConfigDoesNotStopTheBundleOfTheBranch(): void
    {
        // Nobody writes into the pipe, so a git that reads the clone's own settings after the session waits until the job is timed out.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            mkfifo "$TMPDIR/settings"
            git config include.path "$TMPDIR/settings"
            SH);
        $this->timeout = 10;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/settings');
        }

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testACommonFolderTheCliNamesInTheCloneDoesNotStopTheBundleOfTheBranch(): void
    {
        // Git reads the settings of the folder a commondir file names, so the include waits on a pipe nobody writes into.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            mkfifo "$TMPDIR/settings"
            cp -R .git "$TMPDIR/common"
            printf '[include]\n\tpath = %s\n' "$TMPDIR/settings" >> "$TMPDIR/common/config"
            echo "$TMPDIR/common" > .git/commondir
            SH);
        $this->timeout = 10;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/settings');
        }

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testASha256BuildCloneStillHandsBackABundleOfTheBranchAfterItsSettingsAreReplaced(): void
    {
        $this->source = $this->history->folder.'/sha256';
        foreach ([['init', '--quiet', '--object-format=sha256', '--initial-branch=task', $this->source], ['-C', $this->source, 'commit', '--quiet', '--allow-empty', '-m', 'chore: start']] as $command) {
            new Process(['git', '-c', 'user.name=test', '-c', 'user.email=test@intakt.invalid', ...$command], null, $this->environment())->mustRun();
        }
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the task" && git rev-parse HEAD > "$RECORD/head"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringStartsWith("# v3 git bundle\n@object-format=sha256\n", $this->outputFile('handback.bundle'));
        self::assertStringContainsString(trim((string) file_get_contents($this->history->folder.'/head')).' refs/heads/task', $this->outputFile('handback.bundle'));
    }

    public function testCloneSettingsThatCannotBeReplacedHandNoBundleBack(): void
    {
        // A remove that fails on the clone's settings, because a test cannot make settings the job's own user cannot remove; every other removal works, because the output is cleared with it too.
        $remove = (string) new ExecutableFinder()->find('rm');
        file_put_contents($this->bin.'/rm', "#!/bin/sh\ncase \"\$*\" in *.git/config*) exit 1 ;; esac\nexec '{$remove}' \"\$@\"\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli('echo built > built.txt && git add built.txt && git commit --quiet -m "feat: build"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertStringContainsString("no bundle is handed back: the clone's git settings could not be replaced", $this->outputFile('build.log'));
    }

    public function testARepositoryTheCliMakesAboveACloneWhoseHeadItRemovedDoesNotStopTheBundleOfTheBranch(): void
    {
        // Without a HEAD the clone's .git is no repository, so a git that searches upward finds the work area's, whose include waits on a pipe nobody writes into.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            git init --quiet "$TMPDIR"
            mkfifo "$TMPDIR/settings"
            printf '[include]\n\tpath = %s\n' "$TMPDIR/settings" >> "$TMPDIR/.git/config"
            rm .git/HEAD
            SH);
        $this->timeout = 10;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/settings');
        }

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testAGitFolderTheCliTurnsIntoALinkHandsNoBundleBackAndLeavesTheLinkedFilesAlone(): void
    {
        $this->givenTheCli(<<<'SH'
            git commit --quiet --allow-empty -m 'feat: build the task'
            mv .git "$TMPDIR/elsewhere"
            ln -s "$TMPDIR/elsewhere" .git
            echo outside > "$TMPDIR/elsewhere/commondir"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertStringEqualsFile($this->work.'/elsewhere/commondir', "outside\n");
        self::assertStringContainsString("no bundle is handed back: the clone's git settings could not be replaced", $this->outputFile('build.log'));
    }

    public function testAnAlternatesFileThatIsAPipeDoesNotStopTheBundleOfTheBranch(): void
    {
        // Git reads the alternates file for every object it looks up, so a pipe nobody writes into holds the bundle until the job is timed out.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            mkfifo .git/objects/info/alternates
            SH);
        $this->timeout = 10;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/clone/.git/objects/info/alternates');
        }

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testABranchRefTheCliTurnsIntoAPipeEndsTheJobWithinTheBundleLimitWithNoBundleAndTheLoggedReason(): void
    {
        // Record the arguments because the log alone cannot prove which limit the script passed to timeout.
        $timeout = escapeshellarg((string) new ExecutableFinder()->find('timeout'));
        $seconds = self::SHORT_BUNDLE_TIME_LIMIT;
        $this->givenTheTimeout(<<<SH
            if [ "\$5" = bundle ] && [ "\$6" = create ]; then
                echo "\$1 \$2 \$3" >> "\$RECORD/bundle-timeout"
                shift 3
                set -- -k 5 {$seconds} "\$@"
            fi
            exec {$timeout} "\$@"
            SH);
        // Git reads the branch's ref to bundle it, so a pipe nobody writes into would hold the bundle until the job is timed out.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm .git/refs/heads/task
            mkfifo .git/refs/heads/task
            SH);

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/clone/.git/refs/heads/task');
        }

        self::assertSame('-k 5 '.self::BUNDLE_TIME_LIMIT."\n", file_get_contents($this->history->folder.'/bundle-timeout'));
        $this->thenTheBundleWasCut($run);
    }

    public function testAPackedRefsFileTheCliTurnsIntoAPipeEndsTheJobWithinTheBundleLimitWithNoBundleAndTheLoggedReason(): void
    {
        // The branch is packed first, so git has to read packed-refs to find it.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            git pack-refs --all
            rm -f .git/packed-refs
            mkfifo .git/packed-refs
            SH);
        $this->bundleTimeLimit = self::SHORT_BUNDLE_TIME_LIMIT;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/clone/.git/packed-refs');
        }

        $this->thenTheBundleWasCut($run);
    }

    public function testAShallowFileTheCliTurnsIntoAPipeEndsTheJobWithinTheBundleLimitWithNoBundleAndTheLoggedReason(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f .git/shallow
            mkfifo .git/shallow
            SH);
        $this->bundleTimeLimit = self::SHORT_BUNDLE_TIME_LIMIT;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/clone/.git/shallow');
        }

        $this->thenTheBundleWasCut($run);
    }

    public function testABuildLogTheCliTurnsIntoAPipeStillHandsTheBundleBackWithinTheLimit(): void
    {
        // The first append after the session would wait on a pipe nobody reads, so the job would hold its slot.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkfifo "$INTAKT_JOB_OUTPUT/build.log"
            SH);
        $this->timeout = 20;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode());
        self::assertFileExists($this->output.'/handback.bundle');
        self::assertStringContainsString('claude exited with', $this->outputFile('build.log'));
    }

    public function testANonEmptyBuildLogFolderTheCliLeavesWithoutPermissionsStillHandsTheBundleBack(): void
    {
        // A recursive removal cannot empty a folder it may not read, so without the restored permissions the log could not be started again.
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkdir -p "$INTAKT_JOB_OUTPUT/build.log/inner"
            echo planted > "$INTAKT_JOB_OUTPUT/build.log/inner/file"
            echo planted > "$INTAKT_JOB_OUTPUT/build.log/file"
            chmod 000 "$INTAKT_JOB_OUTPUT/build.log/inner" "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertFileIsReadable($this->output.'/build.log');
        self::assertStringStartsWith('claude exited with 0', $this->outputFile('build.log'));
    }

    public function testALinkInABuildLogFolderTheCliLeavesIsRemovedWithoutTouchingItsTarget(): void
    {
        file_put_contents($this->history->folder.'/kept', "kept\n");
        chmod($this->history->folder.'/kept', 0o400);
        $this->givenTheCli(<<<'SH'
            rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkdir "$INTAKT_JOB_OUTPUT/build.log"
            ln -s "$RECORD/kept" "$INTAKT_JOB_OUTPUT/build.log/kept"
            chmod 000 "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame('0400', substr(sprintf('%o', fileperms($this->history->folder.'/kept')), -4));
        self::assertSame("kept\n", file_get_contents($this->history->folder.'/kept'));
        self::assertStringStartsWith('claude exited with 0', $this->outputFile('build.log'));
    }

    public function testAFileHardLinkedIntoABuildLogFolderTheCliLeavesKeepsItsMode(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkdir "$INTAKT_JOB_OUTPUT/build.log"
            printf kept > "$INTAKT_JOB_OUTPUT/kept"
            chmod 400 "$INTAKT_JOB_OUTPUT/kept"
            ln "$INTAKT_JOB_OUTPUT/kept" "$INTAKT_JOB_OUTPUT/build.log/alias"
            chmod 000 "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame('0400', substr(sprintf('%o', fileperms($this->output.'/kept')), -4));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testABuildLogFileTheCliLeavesWithoutPermissionsIsStartedAgainAndTheBundleHandedBack(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            chmod 000 "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringStartsWith('claude exited with 0', $this->outputFile('build.log'));
    }

    public function testABuildLogTheCliTurnsIntoALinkIsRemovedWithoutTouchingItsTarget(): void
    {
        new Filesystem()->mkdir($this->history->folder.'/elsewhere/locked');
        file_put_contents($this->history->folder.'/elsewhere/locked/kept', "kept\n");
        chmod($this->history->folder.'/elsewhere/locked', 0o500);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f "$INTAKT_JOB_OUTPUT/build.log"
            ln -s "$RECORD/elsewhere" "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        $mode = substr(sprintf('%o', fileperms($this->history->folder.'/elsewhere/locked')), -4);
        chmod($this->history->folder.'/elsewhere/locked', 0o700);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertSame('0500', $mode);
        self::assertSame("kept\n", file_get_contents($this->history->folder.'/elsewhere/locked/kept'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertFalse(is_link($this->output.'/build.log'));
        self::assertStringStartsWith('claude exited with 0', $this->outputFile('build.log'));
    }

    public function testABuildLogFolderThatCannotBeRemovedEndsWithTheCodeThatHandsNothingBackAndSaysWhy(): void
    {
        // A remove that does nothing stands in for a removal the job cannot do.
        file_put_contents($this->bin.'/rm', "#!/bin/sh\nexit 0\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            /bin/rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkdir -p "$INTAKT_JOB_OUTPUT/build.log/inner"
            chmod 000 "$INTAKT_JOB_OUTPUT/build.log/inner" "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertStringContainsString('the build log could not be started again', $run->getErrorOutput());
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testABuildLogPipeThatCannotBeRemovedEndsWithTheCodeThatHandsNothingBackInsteadOfWaitingOnIt(): void
    {
        // A remove that does nothing stands in for a removal the job cannot do; the append would then wait on the pipe nobody reads.
        file_put_contents($this->bin.'/rm', "#!/bin/sh\nexit 0\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            /bin/rm -f "$INTAKT_JOB_OUTPUT/build.log"
            mkfifo "$INTAKT_JOB_OUTPUT/build.log"
            SH);
        $this->timeout = 20;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->output.'/build.log');
        }

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertStringContainsString('the build log could not be started again', $run->getErrorOutput());
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    /**
     * @param non-empty-string $remove
     */
    #[TestWith(["#!/bin/sh\nexit 0\n"], 'a removal that does nothing')]
    #[TestWith(["#!/bin/sh\nexit 1\n"], 'a removal that fails')]
    public function testABuildLogLinkThatCannotBeRemovedEndsWithTheCodeThatHandsNothingBackAndLeavesItsTargetEmpty(string $remove): void
    {
        file_put_contents($this->bin.'/rm', $remove);
        chmod($this->bin.'/rm', 0o755);
        file_put_contents($this->history->folder.'/target', '');
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            /bin/rm -f "$INTAKT_JOB_OUTPUT/build.log"
            ln -s "$RECORD/target" "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertStringContainsString('the build log could not be started again', $run->getErrorOutput());
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertSame('', file_get_contents($this->history->folder.'/target'));
    }

    public function testABuildLogLinkToNothingThatCannotBeRemovedEndsWithTheCodeThatHandsNothingBackAndCreatesNoTarget(): void
    {
        file_put_contents($this->bin.'/rm', "#!/bin/sh\nexit 0\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli(<<<'SH'
            /bin/rm -f "$INTAKT_JOB_OUTPUT/build.log"
            ln -s "$RECORD/missing" "$INTAKT_JOB_OUTPUT/build.log"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertFileDoesNotExist($this->history->folder.'/missing');
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testATimeoutWithoutLongOptionsStillHandsTheBundleBack(): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        file_put_contents($this->bin.'/timeout', <<<SH
            #!/bin/sh
            case "\$1" in
                --*) echo 'timeout: unrecognized option' >&2; exit 1 ;;
            esac
            exec '{$timeout}' "\$@"
            SH);
        chmod($this->bin.'/timeout', 0o755);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function testATimeoutThatRejectsTheKillOptionEndsTheJobBeforeTheSessionWithTheLoggedReason(int $status): void
    {
        // Found only at the bundle step, such a timeout would spend the session and then lose its commits behind exit 0.
        $timeout = (string) new ExecutableFinder()->find('timeout');
        $this->givenTheTimeout(<<<SH
            case "\$1" in
                -*) echo 'timeout: unrecognized option' >&2; exit {$status} ;;
            esac
            exec '{$timeout}' "\$@"
            SH);
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testAnImageWithoutATimeoutEndsTheJobBeforeTheSessionWithTheLoggedReason(): void
    {
        $this->givenTheTimeout(<<<'SH'
            echo 'sh: timeout: not found' >&2
            exit 127
            SH);
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testARelativePathEntryDoesNotLetThePreflightCheckAnotherTimeoutThanTheBundleStepUses(): void
    {
        // Because the relative entry names a file in the folder the script starts in and none in the clone, where the bundle step runs.
        $folder = $this->history->folder.'/relative';
        mkdir($folder.'/image-bin', 0o755, true);
        $timeout = (string) new ExecutableFinder()->find('timeout');
        file_put_contents($folder.'/image-bin/timeout', "#!/bin/sh\nexec '{$timeout}' \"\$@\"\n");
        chmod($folder.'/image-bin/timeout', 0o755);
        $this->givenTheTimeout(<<<'SH'
            echo 'timeout: unsupported option' >&2
            exit 2
            SH);
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);
        $this->startFolder = $folder;
        $this->pathHead = 'image-bin:'.$this->bin;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutAndOtherCommandsTheCliPlantsOnThePathAndInTheCloneAreNeverRunByTheHandBackStep(): void
    {
        // A folder of the job's home on the path already holds a working timeout, as an image could leave it, so the builder only has to rewrite it.
        $timeout = (string) new ExecutableFinder()->find('timeout');
        mkdir($this->work.'/bin');
        file_put_contents($this->work.'/bin/timeout', "#!/bin/sh\nexec '{$timeout}' \"\$@\"\n");
        chmod($this->work.'/bin/timeout', 0o755);
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            for name in timeout git rm chmod cp sha256sum; do
                for folder in "$HOME/bin" .; do
                    printf '#!/bin/sh\ntouch "$RECORD/planted-%s"\n' "$name" > "$folder/$name"
                    chmod +x "$folder/$name"
                done
            done
            SH);
        $this->pathHead = '.:'.$this->work.'/bin:'.$this->bin;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame([], glob($this->history->folder.'/planted-*'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testTheBundleStepRunsWithAPathOfOnlyTheFixedSystemFoldersWhateverPathTheJobStartedWith(): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        $this->givenTheTimeout("echo \"\$PATH\" > \"\$RECORD/path\"\nexec '{$timeout}' \"\$@\"");
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the task"');
        $this->pathHead = '.:'.$this->work.':'.$this->bin;

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame($this->bin.':'.self::SYSTEM_PATH."\n", file_get_contents($this->history->folder.'/path'));
    }

    public function testATimeoutTheSystemFoldersNameInsideTheJobsWorkAreaEndsTheJobBeforeTheSession(): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        mkdir($this->work.'/bin');
        file_put_contents($this->work.'/bin/timeout', "#!/bin/sh\nexec '{$timeout}' \"\$@\"\n");
        chmod($this->work.'/bin/timeout', 0o755);
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);
        $this->systemHead = $this->work.'/bin';

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutThatIsALinkInTheSystemFoldersToAFileInTheJobsWorkAreaEndsTheJobBeforeTheSession(): void
    {
        // The link is in the fixture's system folder, outside the work area, so only its target can refuse it.
        mkdir($this->work.'/bin');
        $this->givenAWorkingTimeoutAt($this->work.'/bin/timeout');
        symlink($this->work.'/bin/timeout', $this->bin.'/timeout');
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutWhoseChainOfLinksPassesThroughALinkInTheJobsWorkAreaEndsTheJobBeforeTheSession(): void
    {
        // Both ends are outside the work area, because the builder needs only the link in the middle to point the chain at its own program.
        mkdir($this->history->folder.'/image');
        $this->givenAWorkingTimeoutAt($this->history->folder.'/image/timeout');
        symlink($this->history->folder.'/image/timeout', $this->work.'/redirect');
        symlink($this->work.'/redirect', $this->bin.'/timeout');
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutReachedThroughAFolderLinkInTheJobsWorkAreaEndsTheJobBeforeTheSession(): void
    {
        // No link of the chain itself is in the work area, only a folder of the target's path is a link there, because the builder could point that folder link at another folder just as well.
        mkdir($this->history->folder.'/image');
        $this->givenAWorkingTimeoutAt($this->history->folder.'/image/timeout');
        symlink($this->history->folder.'/image', $this->work.'/tools');
        symlink($this->work.'/tools/timeout', $this->bin.'/timeout');
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutWhoseLinkTargetEndsInANewlineEndsTheJobBeforeTheSession(): void
    {
        // A plain file of the stripped name is allowed, so only a walk that keeps the newline sees the link that leads into the work area.
        mkdir($this->history->folder.'/image');
        $this->givenAWorkingTimeoutAt($this->history->folder.'/image/timeout');
        $this->givenAWorkingTimeoutAt($this->work.'/timeout');
        symlink($this->work.'/timeout', $this->history->folder."/image/timeout\n");
        symlink($this->history->folder."/image/timeout\n", $this->bin.'/timeout');
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutThatIsALinkIntoTheOutputFolderEndsTheJobBeforeTheSession(): void
    {
        $this->givenAWorkingTimeoutAt($this->output.'/timeout');
        symlink($this->output.'/timeout', $this->bin.'/timeout');
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutInAWorkAreaNamedThroughALinkEndsTheJobBeforeTheSession(): void
    {
        // TMPDIR and HOME name the work area through a link, so only the work area's real path matches the timeout's.
        mkdir($this->work.'/bin');
        $this->givenAWorkingTimeoutAt($this->work.'/bin/timeout');
        symlink($this->work.'/bin/timeout', $this->bin.'/timeout');
        symlink($this->work, $this->history->folder.'/named');
        $this->workName = $this->history->folder.'/named';
        $this->givenTheCliRecordsThatItRan();

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout($run);
    }

    public function testATimeoutWhoseLinksAllStayOutsideTheFoldersTheDeveloperCanWriteIsStillUsed(): void
    {
        // A relative link, a folder link and a step back up, none in a folder the builder can write, because an image may link its commands this way and the walk must not refuse them.
        mkdir($this->history->folder.'/image/tools', recursive: true);
        $this->givenAWorkingTimeoutAt($this->history->folder.'/image/tools/timeout');
        symlink('tools', $this->history->folder.'/image/current');
        symlink($this->history->folder.'/image/current/../current/timeout', $this->history->folder.'/image/timeout');
        symlink('../image/timeout', $this->bin.'/timeout');
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
    }

    public function testAGitTheSystemFoldersNameInsideTheJobsWorkAreaEndsTheJobBeforeTheSession(): void
    {
        // A git that does nothing, because the refusal comes before any use of it.
        mkdir($this->work.'/bin');
        file_put_contents($this->work.'/bin/git', "#!/bin/sh\nexit 0\n");
        chmod($this->work.'/bin/git', 0o755);
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);
        $this->systemHead = $this->work.'/bin';

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(1, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("the image's git is not in its system folders\n", $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->history->folder.'/ran');
    }

    public function testAnImageWithoutAGitInItsSystemFoldersEndsTheJobBeforeTheSession(): void
    {
        // A folder that does not exist replaces the system folders, so that only the fixture folder, which holds a timeout and no git, is searched.
        $this->givenTheTimeout("shift 3\nexec \"\$@\"");
        symlink((string) new ExecutableFinder()->find('readlink'), $this->bin.'/readlink');
        $this->givenTheCli('touch "$RECORD/ran"');
        $this->systemPath = $this->history->folder.'/no-such-folder';

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(1, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("the image's git is not in its system folders\n", $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->history->folder.'/ran');
    }

    public function testATimeoutThatReportsTheStatusOfTheGitItEndedStillLogsTheCut(): void
    {
        // The cut must be logged for this timeout too, because it ends with 143, the status of a git ended by TERM, and not with its own 124.
        $timeout = (string) new ExecutableFinder()->find('timeout');
        $this->givenTheTimeout("exec '{$timeout}' --preserve-status \"\$@\"");
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            rm -f .git/shallow
            mkfifo .git/shallow
            SH);
        $this->bundleTimeLimit = self::SHORT_BUNDLE_TIME_LIMIT;

        try {
            $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');
        } finally {
            $this->releaseThePipe($this->work.'/clone/.git/shallow');
        }

        $this->thenTheBundleWasCut($run);
    }

    public function testObjectsTheCliMovedOutOfTheCloneAndNamedInAlternatesHandNoBundleBack(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            mv .git/objects "$TMPDIR/objects"
            mkdir -p .git/objects/info
            echo "$TMPDIR/objects" > .git/objects/info/alternates
            echo "$TMPDIR/objects" > .git/objects/info/http-alternates
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertFileDoesNotExist($this->work.'/clone/.git/objects/info/alternates');
        self::assertFileDoesNotExist($this->work.'/clone/.git/objects/info/http-alternates');
    }

    public function testAnObjectsInfoFolderTheCliTurnsIntoALinkHandsNoBundleBackAndLeavesTheLinkedFilesAlone(): void
    {
        $this->givenTheCli(<<<'SH'
            git commit --quiet --allow-empty -m 'feat: build the task'
            mkdir "$TMPDIR/elsewhere"
            echo outside > "$TMPDIR/elsewhere/alternates"
            rm -rf .git/objects/info
            ln -s "$TMPDIR/elsewhere" .git/objects/info
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertStringEqualsFile($this->work.'/elsewhere/alternates', "outside\n");
        self::assertStringContainsString("no bundle is handed back: the clone's git settings could not be replaced", $this->outputFile('build.log'));
    }

    public function testACliThatTakesAwayEveryPermissionOnTheOutputStillHandsBackTheBundleOfTheBranch(): void
    {
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            chmod 000 "$INTAKT_JOB_OUTPUT"
            SH);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("built\n", $this->fileAtTheBundlesHead('task', 'built.txt'));
        self::assertStringContainsString("claude exited with 0\n", $this->outputFile('build.log'));
    }

    public function testWhatAFailedBundleLeftIsNotHandedBack(): void
    {
        $this->givenGitLeavesAPartialBundleAndFails();
        $this->givenTheCli('echo built > built.txt && git add built.txt && git commit --quiet -m "feat: build"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testAFailedBundleThatCannotBeRemovedEndsWithTheCodeThatHandsNothingBack(): void
    {
        $this->givenGitLeavesAPartialBundleAndFails();
        // A remove that does nothing stands in for a removal the job cannot do.
        file_put_contents($this->bin.'/rm', "#!/bin/sh\nexit 0\n");
        chmod($this->bin.'/rm', 0o755);
        $this->givenTheCli('echo built > built.txt && git add built.txt && git commit --quiet -m "feat: build"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(RunBuildJob::OUTPUT_NOT_CLEARED, $run->getExitCode());
        self::assertStringContainsString('the output folder could not be cleared', $this->outputFile('build.log'));
    }

    public function testAPullRequestTextThatIsALinkIsNotHandedBack(): void
    {
        $this->givenTheCli('ln -s "$RECORD/prompt.md" PR.md');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/pull-request.md');
    }

    public function testAPullRequestDescriptionWhoseDigestFailedBeforeTheSessionIsNotHandedBackEvenWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('PR.md', "feat: an earlier task\n", 'docs: keep an old description');
        $this->givenTheDigestFailsOnItsCall(1);
        $this->givenTheCli('echo "feat: build the task" > PR.md');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/pull-request.md');
        self::assertStringContainsString("PR.md is not handed back: it could not be hashed before the session\n", $this->outputFile('build.log'));
    }

    #[TestWith([1])]
    #[TestWith([0])]
    public function testAPullRequestDescriptionWhoseDigestFailsOrPrintsNothingAfterTheSessionIsNotHandedBack(int $status): void
    {
        $this->history->commitFile('PR.md', "feat: an earlier task\n", 'docs: keep an old description');
        $this->givenTheDigestFailsOnItsCall(2, $status);
        $this->givenTheCli('echo "feat: build the task" > PR.md');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/pull-request.md');
        self::assertStringContainsString("PR.md is not handed back: it could not be hashed after the session\n", $this->outputFile('build.log'));
    }

    public function testAQuestionTheCliWritesInTheCheckoutIsHandedBack(): void
    {
        $this->givenTheCli(<<<'SH'
            printf '{"question":"Which store?","choices":["SQLite"],"recommendation":"SQLite"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"question":"Which store?","choices":["SQLite"],"recommendation":"SQLite"}', $this->outputFile('question.json'));
    }

    public function testARemainderTheCliWritesInTheCheckoutIsHandedBack(): void
    {
        $this->givenTheCli(<<<'SH'
            printf '{"title":"Add the export","body":"Build it."}' > REMAINDER.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"title":"Add the export","body":"Build it."}', $this->outputFile('remainder.json'));
    }

    public function testARemainderTheBranchAlreadyHeldIsNotHandedBackWhenTheCliLeavesItUntouched(): void
    {
        $this->history->commitFile('REMAINDER.json', '{"title":"Old","body":"old"}', 'docs: keep an old remainder');
        $this->givenTheCli('true');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/remainder.json');
    }

    public function testARemainderTheBranchAlreadyHeldIsHandedBackWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('REMAINDER.json', '{"title":"Old","body":"old"}', 'docs: keep an old remainder');
        $this->givenTheCli(<<<'SH'
            printf '{"title":"New","body":"new"}' > REMAINDER.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"title":"New","body":"new"}', $this->outputFile('remainder.json'));
    }

    #[TestWith(['ln -s "$RECORD/prompt.md" REMAINDER.json'])]
    #[TestWith(['ln -s missing REMAINDER.json'])]
    #[TestWith(['mkdir REMAINDER.json'])]
    public function testARemainderTheCliLeavesAsNoRegularFileFailsTheHandBack(string $left): void
    {
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the smaller part" && '.$left);

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheRemainderWasLost($run, 'it is not a regular file');
    }

    public function testALinkTheBranchAlreadyHeldInPlaceOfARemainderStillHandsTheBundleBack(): void
    {
        $this->history->commitLink('REMAINDER.json', 'missing', 'docs: keep a link');
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the task"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileExists($this->output.'/handback.bundle');
        self::assertFileDoesNotExist($this->output.'/remainder.json');
    }

    public function testARemainderWhoseDigestFailedBeforeTheSessionFailsTheHandBack(): void
    {
        $this->history->commitFile('REMAINDER.json', '{"title":"Old","body":"old"}', 'docs: keep an old remainder');
        $this->givenTheDigestFailsOnItsCall(1);
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the smaller part" && echo "{}" > REMAINDER.json');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheRemainderWasLost($run, 'it could not be hashed before the session');
    }

    public function testARemainderTheCliRemovedAfterItsDigestFailedStillHandsTheBundleBack(): void
    {
        $this->history->commitFile('REMAINDER.json', '{"title":"Old","body":"old"}', 'docs: keep an old remainder');
        $this->givenTheDigestFailsOnItsCall(1);
        $this->givenTheCli('git rm --quiet REMAINDER.json && git commit --quiet -m "docs: drop the old remainder"');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileExists($this->output.'/handback.bundle');
    }

    #[TestWith([1])]
    #[TestWith([0])]
    public function testARemainderWhoseDigestFailsOrPrintsNothingAfterTheSessionFailsTheHandBack(int $status): void
    {
        $this->givenTheDigestFailsOnItsCall(1, $status);
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the smaller part" && echo "{}" > REMAINDER.json');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheRemainderWasLost($run, 'it could not be hashed after the session');
    }

    public function testARemainderThatCannotBeCopiedFailsTheHandBack(): void
    {
        $copy = (string) new ExecutableFinder()->find('cp');
        file_put_contents($this->bin.'/cp', <<<SH
            #!/bin/sh
            [ "\$1" != REMAINDER.json ] || exit 1
            exec '{$copy}' "\$@"
            SH);
        chmod($this->bin.'/cp', 0o755);
        $this->givenTheCli('git commit --quiet --allow-empty -m "feat: build the smaller part" && echo text > PR.md && echo "{}" > REMAINDER.json');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        $this->thenTheRemainderWasLost($run, 'it could not be copied');
    }

    public function testAQuestionIsHandedBackAlsoNextToARemainderThatCannotBeCollected(): void
    {
        $this->givenTheCli('echo "{}" > QUESTION.json && mkdir REMAINDER.json');

        $run = $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("{}\n", $this->outputFile('question.json'));
    }

    public function testARemainderPlantedInTheOutputFolderIsNotHandedBack(): void
    {
        file_put_contents($this->output.'/remainder.json', '{"title":"Planted","body":"planted"}');
        $this->givenTheCli('true');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/remainder.json');
    }

    public function testAQuestionTheBranchAlreadyHeldIsNotHandedBackWhenTheCliLeavesItUntouched(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli('true');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    public function testAQuestionTheBranchAlreadyHeldIsHandedBackWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli(<<<'SH'
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"question":"New?","choices":["b"],"recommendation":"b"}', $this->outputFile('question.json'));
    }

    // The checkout converts the line endings, so it holds other bytes than the commit: only the checkout's own bytes at the start tell an untouched question from a rewritten one.
    #[TestWith(["QUESTION.json text eol=crlf\n"])]
    #[TestWith(["* text=auto eol=crlf\n"])]
    public function testAQuestionTheCheckoutConvertsTheLineEndingsOfIsNotHandedBackWhenTheCliLeavesItUntouched(string $attributes): void
    {
        $this->history->commitFile('.gitattributes', $attributes, 'chore: check the question out with other line endings');
        $this->history->commitFile('QUESTION.json', "{\"question\":\"Old?\",\"choices\":[\"a\"],\"recommendation\":\"a\"}\n", 'docs: keep an old question');
        $this->givenTheCli('cp QUESTION.json "$RECORD/checked-out.json"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertStringEndsWith("}\r\n", (string) file_get_contents($this->history->folder.'/checked-out.json'));
        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    public function testAQuestionTheCheckoutConvertsTheLineEndingsOfIsHandedBackWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('.gitattributes', "QUESTION.json text eol=crlf\n", 'chore: check the question out with other line endings');
        $this->history->commitFile('QUESTION.json', "{\"question\":\"Old?\",\"choices\":[\"a\"],\"recommendation\":\"a\"}\n", 'docs: keep an old question');
        $this->givenTheCli(<<<'SH'
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"question":"New?","choices":["b"],"recommendation":"b"}', $this->outputFile('question.json'));
    }

    public function testAQuestionTheBranchAlreadyHeldIsNotHandedBackWhenTheCliOnlyCommitsItsCheckedOutBytes(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli(<<<'SH'
            echo 'built' > built.txt
            git add built.txt
            git commit --quiet -m 'feat: build the task'
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
        self::assertFileExists($this->output.'/handback.bundle');
    }

    public function testAnUntouchedQuestionInACloneWhoseGitConfigTheCliBrokeIsNotHandedBack(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli("echo '[broken' >> .git/config");

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    // A hash git takes in the clone follows the clone's object format, which the builder can write, so the same bytes would get another hash after the session.
    public function testAnUntouchedQuestionInACloneWhoseObjectFormatTheCliSwitchedIsNotHandedBack(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli(<<<'SH'
            git config core.repositoryformatversion 1
            git config extensions.objectFormat sha256
            git config extensions.objectFormat > "$RECORD/object-format"
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame("sha256\n", (string) file_get_contents($this->history->folder.'/object-format'));
        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    public function testARewrittenQuestionInACloneWhoseObjectFormatTheCliSwitchedIsHandedBack(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheCli(<<<'SH'
            git config core.repositoryformatversion 1
            git config extensions.objectFormat sha256
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertSame('{"question":"New?","choices":["b"],"recommendation":"b"}', $this->outputFile('question.json'));
    }

    public function testAQuestionWhoseDigestFailedBeforeTheSessionIsNotHandedBackEvenWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheDigestFailsOnItsCall(1);
        $this->givenTheCli(<<<'SH'
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
        self::assertStringContainsString("QUESTION.json is not handed back: it could not be hashed before the session\n", $this->outputFile('build.log'));
    }

    public function testADigestThatFailedBeforeTheSessionIsLoggedEvenWhenTheCliRemovesTheQuestion(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheDigestFailsOnItsCall(1);
        $this->givenTheCli('rm QUESTION.json');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
        self::assertStringContainsString("QUESTION.json is not handed back: it could not be hashed before the session\n", $this->outputFile('build.log'));
    }

    public function testAQuestionWhoseDigestFailsAfterTheSessionIsNotHandedBackEvenWhenTheCliRewritesIt(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheDigestFailsOnItsCall(2);
        $this->givenTheCli(<<<'SH'
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
        self::assertStringContainsString("QUESTION.json is not handed back: it could not be hashed after the session\n", $this->outputFile('build.log'));
    }

    public function testADigestThatPrintsNothingAfterTheSessionHandsNoQuestionBack(): void
    {
        $this->history->commitFile('QUESTION.json', '{"question":"Old?","choices":["a"],"recommendation":"a"}', 'docs: keep an old question');
        $this->givenTheDigestFailsOnItsCall(2, 0);
        $this->givenTheCli(<<<'SH'
            printf '{"question":"New?","choices":["b"],"recommendation":"b"}' > QUESTION.json
            SH);

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
        self::assertStringContainsString("QUESTION.json is not handed back: it could not be hashed after the session\n", $this->outputFile('build.log'));
    }

    public function testAQuestionThatIsALinkIsNotHandedBack(): void
    {
        $this->givenTheCli('ln -s "$RECORD/prompt.md" QUESTION.json');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    public function testAQuestionTheCliWritesIntoTheOutputIsNotHandedBack(): void
    {
        $this->givenTheCli('echo planted > "$INTAKT_JOB_OUTPUT/question.json"');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertFileDoesNotExist($this->output.'/question.json');
    }

    public function testTheClisErrorOutputGoesToTheLogAndItsStreamDoesNot(): void
    {
        $this->givenTheCli('echo "{\"type\":\"result\"}"; echo "warning" >&2');

        $this->whenTheBuildRuns('task', 'claude-sonnet-5-5');

        self::assertStringContainsString("warning\n", $this->outputFile('build.log'));
        self::assertStringNotContainsString('{"type":"result"}', $this->outputFile('build.log'));
    }

    public function testABranchTheBuildCloneDoesNotHoldRunsNoCli(): void
    {
        $this->givenTheCli('touch "$RECORD/ran"');

        $run = $this->whenTheBuildRuns('another-task', 'claude-sonnet-5-5');

        self::assertNotSame(0, $run->getExitCode());
        self::assertFileDoesNotExist($this->history->folder.'/ran');
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    public function testABranchNameThatReadsAsAnOptionRunsNoCli(): void
    {
        $this->givenTheCli('touch "$RECORD/ran"');

        $run = $this->whenTheBuildRuns('--orphan', 'claude-sonnet-5-5');

        self::assertNotSame(0, $run->getExitCode());
        self::assertFileDoesNotExist($this->history->folder.'/ran');
    }

    public function testTheCliGetsTheGatewayAndItsPassWhateverLoginsTheImageSets(): void
    {
        $this->givenTheCli('printf "%s\n" "$CLAUDE_CODE_OAUTH_TOKEN" "${ANTHROPIC_API_KEY-unset}" "${ANTHROPIC_AUTH_TOKEN-unset}" "$ANTHROPIC_BASE_URL" "$NO_PROXY" "$no_proxy" > "$RECORD/environment"');
        $this->gateway = ['http://egress-proxy:3129', 'the-pass'];
        $this->image = ['ANTHROPIC_API_KEY' => 'PLANT-image-key', 'ANTHROPIC_AUTH_TOKEN' => 'PLANT-image-auth', 'ANTHROPIC_BASE_URL' => 'http://localhost:9', 'CLAUDE_CODE_OAUTH_TOKEN' => 'PLANT-image-token', 'NO_PROXY' => 'localhost', 'no_proxy' => ''];

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("the-pass\nunset\nunset\nhttp://egress-proxy:3129\nlocalhost,egress-proxy\negress-proxy\n", (string) file_get_contents($this->history->folder.'/environment'));
    }

    public function testTheGatewayIsInTheSettingsTheCloneCannotOverrideAndInNoCommandAfterTheSession(): void
    {
        $this->givenTheCli('printf "%s\n" "$@" > "$RECORD/arguments"');
        $this->gateway = ['http://egress-proxy:3129', 'the-pass'];
        // A git in the fixture's system folder, because the bundle step after the session runs git from there and so shows whether the pass was still exported.
        $git = (string) new ExecutableFinder()->find('git');
        file_put_contents($this->bin.'/git', "#!/bin/sh\nprintf '%s\\n' \"\${CLAUDE_CODE_OAUTH_TOKEN-unset}\" >> \"\$RECORD/git-environment\"\nexec ".escapeshellarg($git)." \"\$@\"\n");
        chmod($this->bin.'/git', 0o755);

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(['env' => ['BASH_DEFAULT_TIMEOUT_MS' => '1800000', 'BASH_MAX_TIMEOUT_MS' => '1800000', 'ANTHROPIC_BASE_URL' => 'http://egress-proxy:3129']], $this->settingsArgument());
        self::assertSame(['unset'], array_values(array_unique(explode("\n", trim((string) file_get_contents($this->history->folder.'/git-environment'))))));
    }

    public function testAGatewayWithoutAPassEndsTheJobBeforeTheCliRuns(): void
    {
        $this->givenTheCliRecordsThatItRan();
        $this->gateway = ['http://egress-proxy:3129'];

        $run = $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame(RunBuildJob::NO_GATEWAY_PASS, $run->getExitCode());
        self::assertFileDoesNotExist($this->history->folder.'/ran');
        self::assertStringEndsWith("the login gateway has no pass\n", $this->outputFile('build.log'));
    }

    public function testCodexWithoutALoginGatewayEndsTheJobBeforeTheCliRuns(): void
    {
        $this->givenTheCodexCli('touch "$RECORD/ran"');
        $this->gateway = ['', '', 'codex'];

        $run = $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(RunBuildJob::NO_GATEWAY_PASS, $run->getExitCode());
        self::assertFileDoesNotExist($this->history->folder.'/ran');
        self::assertStringEndsWith("codex has no login gateway\n", $this->outputFile('build.log'));
    }

    public function testCodexGetsTheGatewayItsPassAndAHomeWithoutALoginWhateverTheImageSets(): void
    {
        $this->givenTheCodexCli('printf "%s\n" "$INTAKT_GATEWAY_PASS" "${CODEX_HOME##*/}" "$NO_PROXY" "${CLAUDE_CODE_OAUTH_TOKEN-unset}" > "$RECORD/environment"; ls -A "$CODEX_HOME" > "$RECORD/home"; printf "%s\n" "$@" > "$RECORD/arguments"');
        $this->gateway = ['http://egress-proxy:3129', 'the-pass', 'codex'];
        $this->image = ['CODEX_HOME' => 'home-of-the-image', 'NO_PROXY' => 'localhost'];

        $run = $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame("the-pass\ncodex-home\nlocalhost,egress-proxy\nunset\n", (string) file_get_contents($this->history->folder.'/environment'));
        self::assertSame('', (string) file_get_contents($this->history->folder.'/home'));
        self::assertStringContainsString("model_providers.intakt.base_url=\"http://egress-proxy:3129/backend-api/codex\"\n", (string) file_get_contents($this->history->folder.'/arguments'));
        self::assertStringContainsString("no usage is handed back: the session's files could not be filtered\n", $this->outputFile('build.log'));
    }

    public function testCodexRunsTheModelWithTheGatewayAsItsProviderAndThePromptOnItsInput(): void
    {
        $this->givenTheCodexCli('printf "%s\n" "$@" > "$RECORD/arguments"; cat > "$RECORD/input"');
        $this->gateway = ['http://egress-proxy:3129', 'the-pass', 'codex'];

        $run = $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame([
            'exec', '--json', '--ignore-user-config', '--dangerously-bypass-approvals-and-sandbox',
            '--model', 'gpt-6.3-astra',
            '--config', 'model_provider="intakt"',
            '--config', 'model_providers.intakt.name="intakt"',
            '--config', 'model_providers.intakt.base_url="http://egress-proxy:3129/backend-api/codex"',
            '--config', 'model_providers.intakt.env_key="INTAKT_GATEWAY_PASS"',
            '--config', 'model_providers.intakt.wire_api="responses"',
            '--config', 'web_search="disabled"',
            '--config', 'analytics.enabled=false',
            '-',
        ], file($this->history->folder.'/arguments', FILE_IGNORE_NEW_LINES));
        self::assertSame("Build the task.\n", (string) file_get_contents($this->history->folder.'/input'));
    }

    public function testACodexSessionsUsageCountsEachRequestOfItsSessionFilesOnceWithTheCachedTokensTakenOffTheInput(): void
    {
        $this->givenTheCodexSession(
            $this->sessionFile(
                'main',
                ['type' => 'response_item', 'payload' => ['type' => 'custom_tool_call_output', 'output' => json_encode($this->request('planted', [900, 0, 0, 900]), JSON_THROW_ON_ERROR)]],
                $this->request('resp_1', [1000, 400, 50, 10]),
                $this->request('resp_2', [2000, 2000, 0, 20]),
            ),
            // With a request of the main file in it too, because a sub-agent can start from a copy of its history.
            $this->sessionFile('sub-agent', $this->request('resp_1', [1000, 400, 50, 10]), $this->request('resp_3', [7, 0, 0, 1])),
            $this->printed(['type' => 'turn.completed', 'usage' => ['input_tokens' => 3000, 'cached_input_tokens' => 2400, 'output_tokens' => 30]]),
        );

        $run = $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertSame(
            ['input_tokens' => 550 + 7, 'output_tokens' => 10 + 20 + 1, 'cache_read_input_tokens' => 400 + 2000, 'cache_creation_input_tokens' => 50],
            array_diff_key(SessionLog::usageIn($this->outputFile('usage.log'))->payload(), ['reading' => true]),
        );
        self::assertStringNotContainsString('planted', $this->outputFile('usage.log'));
        self::assertStringNotContainsString('no usage is handed back', $this->outputFile('build.log'));
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[TestWith([['response_id' => null]], 'no id')]
    #[TestWith([['response_id' => 'resp "x"']], 'an id of another form')]
    #[TestWith([['usage' => null]], 'no usage')]
    #[TestWith([['usage' => ['input_tokens' => 1.5, 'cached_input_tokens' => 0, 'cache_write_input_tokens' => 0, 'output_tokens' => 1]]], 'a fraction')]
    #[TestWith([['usage' => ['input_tokens' => 1, 'cached_input_tokens' => 0, 'cache_write_input_tokens' => 0, 'output_tokens' => -1]]], 'a negative count')]
    #[TestWith([['usage' => ['input_tokens' => 1, 'cached_input_tokens' => 0, 'output_tokens' => 1]]], 'a missing count')]
    #[TestWith([['usage' => ['input_tokens' => 9, 'cached_input_tokens' => 5, 'cache_write_input_tokens' => 5, 'output_tokens' => 1]]], 'more cached than sent')]
    #[TestWith([['usage' => ['nested' => ['input_tokens' => 1, 'cached_input_tokens' => 0, 'cache_write_input_tokens' => 0, 'output_tokens' => 1]]]], 'counts one level too deep')]
    #[TestWith([['usage' => ['input_tokens' => BuildUsage::MOST + 1, 'cached_input_tokens' => 0, 'cache_write_input_tokens' => 0, 'output_tokens' => 1]]], 'a count past the most')]
    public function testACodexRequestWithoutAnIdOrWithCountsThatCannotBeRightMakesTheUsageMalformed(array $payload): void
    {
        $broken = $this->request('resp_2', [1, 0, 0, 1]);
        $broken['payload'] = [...$broken['payload'], ...$payload];
        $this->givenTheCodexSession($this->sessionFile('main', $this->request('resp_1', [10, 0, 0, 1]), $broken));

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(UsageReading::Malformed, SessionLog::usageIn($this->outputFile('usage.log'))->reading);
    }

    public function testACodexCountOfExactlyTheMostTheReaderAcceptsIsCounted(): void
    {
        $this->givenTheCodexSession($this->sessionFile('main', $this->request('resp_1', [BuildUsage::MOST, 0, 0, 0])));

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(BuildUsage::MOST, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->inputTokens);
    }

    #[TestWith(['', UsageReading::Read], 'as its file\'s last line')]
    #[TestWith(['\n{"type":"event_msg"}\n', UsageReading::Malformed], 'with a line after it')]
    public function testACodexRequestCutBeforeItsEndIsNotCountedOnlyAsItsFilesLastLine(string $after, UsageReading $reading): void
    {
        $this->givenTheCodexSession(
            $this->sessionFile('a', $this->request('resp_1', [10, 0, 0, 1])),
            'printf \'{"type":"token_usage_record","payload":{"response_id":"resp_2","usage":{"input_tokens":5'.$after.'\' >> "$CODEX_HOME/sessions/a.jsonl"',
            $this->sessionFile('b', $this->request('resp_3', [20, 0, 0, 1])),
        );

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        $usage = SessionLog::usageIn($this->outputFile('usage.log'));
        self::assertSame([$reading, UsageReading::Read === $reading ? 32 : null], [$usage->reading, $usage->usage?->total()]);
    }

    public function testOnlyRegularFilesOfACodexSessionAreReadForItsUsageAndAPlantedOneIsReplaced(): void
    {
        $this->givenTheCodexSession(
            $this->sessionFile('main', $this->request('resp_1', [10, 0, 0, 1])),
            'mkfifo "$CODEX_HOME/sessions/pipe.jsonl"',
            'cp "$CODEX_HOME/sessions/main.jsonl" "$RECORD/elsewhere"; sed -i s/resp_1/resp_2/ "$RECORD/elsewhere"; ln -s "$RECORD/elsewhere" "$CODEX_HOME/sessions/link.jsonl"',
            'echo planted > "$INTAKT_JOB_OUTPUT/usage.log"',
        );

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame(
            '{"type":"assistant","message":{"id":"resp_1","usage":{"input_tokens":10,"output_tokens":1,"cache_read_input_tokens":0,"cache_creation_input_tokens":0}}}'."\n",
            $this->outputFile('usage.log'),
        );
    }

    public function testAJobKilledDuringACodexSessionHasAlreadyHandedBackTheUsageOfTheLastReport(): void
    {
        // The kill follows the record only once the output holds it, so the order is forced.
        $this->givenTheCodexSession(
            $this->sessionFile('main', $this->request('resp_1', [10, 4, 0, 1])),
            $this->waitUntil('grep -q resp_1 "$INTAKT_JOB_OUTPUT/usage.log"'),
            'kill -s KILL "$PPID"',
        );

        try {
            $this->whenTheBuildRuns('task', 'gpt-6.3-astra', allowance: 15);
            self::fail('The script was not killed.');
        } catch (ProcessSignaledException $killed) {
            self::assertSame(9, $killed->getSignal());
        }

        self::assertSame(11, SessionLog::usageIn($this->outputFile('usage.log'))->usage?->total());
    }

    public function testTheProgressReportOfACodexSessionFingerprintsItsCommandsAndNeverHoldsTheirText(): void
    {
        $command = fn (string $id, string $output, int $exit): string => $this->printed(
            ['type' => 'item.started', 'item' => ['id' => 'wrap_'.$id, 'type' => 'tool_call', 'tool' => 'exec']],
            ['type' => 'item.started', 'item' => ['id' => $id, 'type' => 'command_execution', 'command' => 'bash -lc \'SYNTHETIC_PRIVATE "x"\'', 'aggregated_output' => '', 'exit_code' => null, 'status' => 'in_progress']],
            ['type' => 'item.completed', 'item' => ['id' => $id, 'type' => 'command_execution', 'command' => 'bash -lc \'SYNTHETIC_PRIVATE "x"\'', 'aggregated_output' => $output, 'exit_code' => $exit, 'status' => 0 === $exit ? 'completed' : 'failed']],
            ['type' => 'item.completed', 'item' => ['id' => 'wrap_'.$id, 'type' => 'tool_call', 'tool' => 'exec']],
            ['type' => 'item.completed', 'item' => ['id' => 'said_'.$id, 'type' => 'agent_message', 'text' => 'SYNTHETIC_PRIVATE said']],
        );
        $this->givenTheCodexSession(
            $command('item_1', "SYNTHETIC_PRIVATE {\n", 0),
            $command('item_2', "SYNTHETIC_PRIVATE {\n", 0),
            $command('item_3', "SYNTHETIC_PRIVATE {\n", 3),
            'printf \'{"type":"item.started","item":{"id":"item_4","type":"command_execution","command":"half\'',
            $this->waitUntil('[ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress")" = 7 ]'),
            'cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"',
        );

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        $report = (string) file_get_contents($this->history->folder.'/progress');
        self::assertMatchesRegularExpression('/\A\n(?:running|idle)\ncall ([0-9a-f]{40})\nresult ([0-9a-f]{40})\ncall \1\nresult \2\ncall \1\nerror (?!\2)[0-9a-f]{40}\n\z/', $report);
        self::assertStringNotContainsString('SYNTHETIC_PRIVATE', $report.$this->outputFile('build.log'));
    }

    public function testCodexStepsWhoseEventsLeaveOutWhatTheyDidNeverLookLikeARepeatedStep(): void
    {
        $edit = static fn (string $event, int $step, string $status): array => ['type' => 'item.'.$event, 'item' => ['id' => 'item_'.$step, 'type' => 'file_change', 'changes' => [['path' => 'src/a.php', 'kind' => 'update']], 'status' => $status]];
        $events = [];
        foreach (range(1, 4) as $step) {
            $events[] = $edit('started', $step, 'in_progress');
            $events[] = $edit('completed', $step, 'failed');
        }
        $this->givenTheCodexSession(
            $this->printed(...$events),
            $this->waitUntil('[ "$(grep -c . "$INTAKT_JOB_OUTPUT/progress")" = 9 ]'),
            'cp "$INTAKT_JOB_OUTPUT/progress" "$RECORD/progress"',
        );

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        preg_match_all('/^(call|error) ([0-9a-f]{40})$/m', (string) file_get_contents($this->history->folder.'/progress'), $found, PREG_SET_ORDER);
        $entries = array_map(static fn (array $entry): array => [$entry[1], $entry[2]], $found);
        self::assertCount(8, $entries);
        self::assertNull(RecentToolSteps::paired($entries)->stuckPattern());
    }

    public function testACodexCommandCountsAsRunningInItsOwnSessionWhileAHelperInTheClisSessionDoesNot(): void
    {
        // The report is awaited with builtins and one command at a time, because each look waits for the state it expects.
        $this->givenTheCodexSession(
            'sleep 30 & helper=$!',
            $this->waitUntil('[ -f "$INTAKT_JOB_OUTPUT/progress" ]'),
            $this->waitUntil('grep -qx idle "$INTAKT_JOB_OUTPUT/progress"'),
            'echo "idle with a helper" >> "$RECORD/seen"',
            'setsid sleep 30 & command=$!',
            $this->waitUntil('grep -qx running "$INTAKT_JOB_OUTPUT/progress"'),
            'echo "running with a command" >> "$RECORD/seen"',
            'kill "$command"; wait "$command"',
            $this->waitUntil('grep -qx idle "$INTAKT_JOB_OUTPUT/progress"'),
            'echo "idle again" >> "$RECORD/seen"',
            'kill "$helper"',
        );

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame("idle with a helper\nrunning with a command\nidle again\n", (string) file_get_contents($this->history->folder.'/seen'));
    }

    public function testTheConversationOfACodexSessionHoldsItsCompletedMessagesInOrderAndNothingElse(): void
    {
        $this->givenTheCodexSession($this->printed(
            ['type' => 'turn.started'],
            ['type' => 'item.completed', 'item' => ['id' => 'item_0', 'type' => 'reasoning', 'text' => 'SYNTHETIC_PRIVATE']],
            ['type' => 'item.started', 'item' => ['id' => 'item_1', 'type' => 'agent_message', 'text' => 'I read']],
            ['type' => 'item.completed', 'item' => ['id' => 'item_1', 'type' => 'agent_message', 'text' => "I read \"a.txt\".\nNext: {the test}."]],
            ['type' => 'item.completed', 'item' => ['id' => 'item_2', 'type' => 'command_execution', 'command' => 'SYNTHETIC_PRIVATE', 'aggregated_output' => '{"type":"agent_message","text":"SYNTHETIC_PRIVATE"}', 'exit_code' => 0, 'status' => 'completed']],
            ['type' => 'item.completed', 'item' => ['id' => 'item_3', 'type' => 'agent_message', 'text' => 'The test fails as it should.']],
            ['type' => 'turn.failed', 'error' => ['message' => 'SYNTHETIC_PRIVATE']],
        ), 'exit 1');

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertSame("I read \"a.txt\".\nNext: {the test}.\n\nThe test fails as it should.", SessionConversation::fromHandedBack($this->outputFile('conversation.log')));
        self::assertFileDoesNotExist($this->output.'/context.log');
    }

    public function testTheConversationOfACodexSessionKeepsItsNewestPartWithinItsBound(): void
    {
        $this->givenTheCodexSession($this->printed(...array_map(
            static fn (string $said): array => ['type' => 'item.completed', 'item' => ['id' => 'item_'.$said, 'type' => 'agent_message', 'text' => $said.' '.str_repeat('x', 30000)]],
            ['first', 'second', 'third'],
        )));

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        $kept = $this->outputFile('conversation.log');
        self::assertLessThanOrEqual(SessionConversation::MOST_BYTES, strlen($kept));
        self::assertSame(['"second', '"third'], array_map(static fn (string $line): string => explode(' ', $line)[0], explode("\n", trim($kept))));
    }

    public function testACodexStreamTheSessionReplacedByALinkHandsNoConversationBack(): void
    {
        $this->givenTheCodexSession('rm "$TMPDIR/session.jsonl"; ln -s "$RECORD/elsewhere" "$TMPDIR/session.jsonl"; echo \'"planted"\' > "$INTAKT_JOB_OUTPUT/conversation.log"');

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertFileDoesNotExist($this->output.'/conversation.log');
    }

    #[TestWith([false], 'a folder')]
    #[TestWith([true], 'a link to a folder')]
    public function testCodexNeverStartsInAHomeThatHeldALoginBeforeTheSession(bool $linked): void
    {
        $this->givenTheCodexCli('touch "$RECORD/ran"');
        $this->gateway = ['http://egress-proxy:3129', 'the-pass', 'codex'];
        $home = $linked ? $this->work.'/earlier-home' : $this->work.'/codex-home';
        mkdir($home);
        file_put_contents($home.'/auth.json', 'dummy login');
        if ($linked) {
            symlink($home, $this->work.'/codex-home');
        }

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertFileDoesNotExist($this->history->folder.'/ran');
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertStringContainsString("codex got no new home of its own\n", $this->outputFile('build.log'));
    }

    #[TestWith([false], 'a folder')]
    #[TestWith([true], 'a link to a folder')]
    public function testSessionFilesInAHomeThatStoodBeforeTheBuildAreNotHandedBackAsItsUsage(bool $linked): void
    {
        $this->givenTheCodexSession('touch "$RECORD/ran"');
        $home = $linked ? $this->work.'/earlier-home' : $this->work.'/codex-home';
        new Filesystem()->dumpFile($home.'/sessions/old.jsonl', json_encode($this->request('resp_old', [10, 0, 0, 1]), JSON_THROW_ON_ERROR)."\n");
        if ($linked) {
            symlink($home, $this->work.'/codex-home');
        }

        $this->whenTheBuildRuns('task', 'gpt-6.3-astra');

        self::assertFileDoesNotExist($this->output.'/usage.log');
        self::assertStringContainsString("no usage is handed back: codex did not run\n", $this->outputFile('build.log'));
    }

    public function testABuildWithoutALoginLeavesTheCliTheLoginOfTheImage(): void
    {
        $this->givenTheCli('printf "%s\n" "${CLAUDE_CODE_OAUTH_TOKEN-unset}" > "$RECORD/environment"');
        $this->image = ['CLAUDE_CODE_OAUTH_TOKEN' => 'PLANT-image-token'];

        $this->whenTheBuildRuns('task', 'claude-opus-5-5');

        self::assertSame("PLANT-image-token\n", (string) file_get_contents($this->history->folder.'/environment'));
    }

    protected function setUp(): void
    {
        $this->history = new BuildHistory();
        $this->output = $this->history->folder.'/output';
        $this->work = $this->history->folder.'/job';
        $this->bin = $this->history->folder.'/bin';
        $this->prompt = $this->history->folder.'/prompt.md';
        new Filesystem()->mkdir([$this->output, $this->work, $this->bin]);
        file_put_contents($this->prompt, "Build the task.\n");
    }

    protected function tearDown(): void
    {
        // A scripted CLI may take the output's permissions away, which would stop the removal.
        new Filesystem()->chmod($this->output, 0o700);
        $this->history->remove();
    }

    private function givenTheCli(string $script): void
    {
        file_put_contents($this->bin.'/claude', "#!/bin/sh\n".$script."\n");
        chmod($this->bin.'/claude', 0o755);
    }

    private function givenTheCodexCli(string $script): void
    {
        file_put_contents($this->bin.'/codex', "#!/bin/sh\n".$script."\n");
        chmod($this->bin.'/codex', 0o755);
    }

    // As Codex 0.179.0 writes it, with the running total beside the request's own counts, because a filter could take the one for the other; the counts are the input, cached, cache write and output tokens.
    /**
     * @param array{int, int, int, int} $counts
     *
     * @return array{timestamp: string, ordinal: int, type: string, payload: array<string, mixed>}
     */
    private function request(string $id, array $counts): array
    {
        [$input, $cached, $stored, $output] = $counts;
        $usage = ['input_tokens' => $input, 'cached_input_tokens' => $cached, 'cache_write_input_tokens' => $stored, 'output_tokens' => $output, 'reasoning_output_tokens' => 0, 'total_tokens' => $input + $output];

        return ['timestamp' => '2026-12-29T09:30:22.501Z', 'ordinal' => 16, 'type' => 'token_usage_record', 'payload' => ['thread_id' => 't', 'response_id' => $id, 'model' => 'gpt-6.3-astra', 'usage' => $usage, 'thread_token_usage' => [...$usage, 'input_tokens' => 999999]]];
    }

    /**
     * @param array<string, mixed> ...$records
     */
    private function sessionFile(string $name, array ...$records): string
    {
        return sprintf("mkdir -p \"\$CODEX_HOME/sessions\"\n{\n%s\n} > \"\$CODEX_HOME/sessions/%s.jsonl\"", $this->printed(...$records), $name);
    }

    private function givenTheCodexSession(string ...$steps): void
    {
        $this->givenTheCodexCli(implode("\n", $steps));
        $this->gateway = ['http://egress-proxy:3129', 'the-pass', 'codex'];
    }

    // Bounded, so a state that never comes fails its test instead of holding the script until its time limit.
    private function waitUntil(string $condition): string
    {
        return sprintf("tries=0\nuntil { %s; } 2> /dev/null || [ \"\$tries\" -ge 60 ]; do\n    tries=\$((tries + 1))\n    sleep 0.1\ndone\n{ %s; } 2> /dev/null || exit 1", $condition, $condition);
    }

    /**
     * @param array<string, int>                          $usage
     * @param array{string, string, array<string, mixed>} ...$calls
     *
     * @return array<string, mixed>
     */
    private function calls(string $id, array $usage, array ...$calls): array
    {
        $content = array_map(static fn (array $call): array => ['type' => 'tool_use', 'id' => $call[0], 'name' => $call[1], 'input' => $call[2]], $calls);

        return ['type' => 'assistant', 'message' => ['id' => $id, 'type' => 'message', 'role' => 'assistant', 'content' => $content, 'usage' => $usage], 'session_id' => '5e55'];
    }

    /**
     * @param array{string, mixed} ...$results
     *
     * @return array<string, mixed>
     */
    private function results(array ...$results): array
    {
        $content = array_map(static fn (array $result): array => ['tool_use_id' => $result[0], 'type' => 'tool_result', 'content' => $result[1], 'is_error' => false], $results);

        return ['type' => 'user', 'message' => ['role' => 'user', 'content' => $content], 'session_id' => '5e55', 'tool_use_result' => ['stdout' => 'SYNTHETIC_PRIVATE_COPY']];
    }

    // One line of compact JSON with its type first and slashes unescaped for each record, because the filters read the stream as the CLI writes it.
    /**
     * @param array<string, mixed> ...$records
     */
    private function printed(array ...$records): string
    {
        return implode("\n", array_map(static fn (array $record): string => 'printf "%s\n" '.escapeshellarg(json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), $records));
    }

    private function givenTheTimeout(string $script): void
    {
        file_put_contents($this->bin.'/timeout', "#!/bin/sh\n".$script."\n");
        chmod($this->bin.'/timeout', 0o755);
    }

    private function givenAWorkingTimeoutAt(string $path): void
    {
        $timeout = (string) new ExecutableFinder()->find('timeout');
        file_put_contents($path, "#!/bin/sh\nexec '{$timeout}' \"\$@\"\n");
        chmod($path, 0o755);
    }

    private function givenTheCliRecordsThatItRan(): void
    {
        $this->givenTheCli(<<<'SH'
            touch "$RECORD/ran"
            git commit --quiet --allow-empty -m 'feat: build the task'
            SH);
    }

    // With shell builtins only, so the CLI starts no process the report would count; twice, because the first report after a step may have been taken before it, and the next one only after the first was written.
    private function givenTheCliRecordsTheProgressReportAfter(string $steps, string $reportInterval = '0.1'): void
    {
        $this->reportInterval = $reportInterval;
        $this->givenTheCli(<<<SH
            next_report() {
                : > "\$INTAKT_JOB_OUTPUT/progress"
                until { read -r fingerprint && read -r command; } < "\$INTAKT_JOB_OUTPUT/progress" 2> /dev/null; do :; done
            }
            reported() {
                next_report
                next_report
                echo "\$fingerprint \$command" >> "\$RECORD/reports"
            }
            {$steps}
            SH);
    }

    /**
     * @return list<string>
     */
    private function recordedReports(): array
    {
        $recorded = file($this->history->folder.'/reports', FILE_IGNORE_NEW_LINES);

        return false === $recorded ? [] : $recorded;
    }

    private function thenTheJobEndedBeforeTheSessionBecauseOfItsTimeout(Process $run): void
    {
        self::assertSame(1, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertStringContainsString("the image's timeout cannot bound the bundle step\n", $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->history->folder.'/ran');
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
    }

    // A git still waiting on the pipe would outlive the test, and an empty file takes the pipe's place because git reads its settings more than once.
    private function releaseThePipe(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }

        // Read and write, because that open never waits for the other end.
        $pipe = fopen($path, 'r+');
        if (false === $pipe) {
            throw new RuntimeException('the pipe could not be opened');
        }

        unlink($path);
        touch($path);
        fclose($pipe);
    }

    // Each sleep reports its own process id, because the CI image has no procps to look it up with.
    private function givenSleepRecordsItsProcess(): void
    {
        $sleep = new ExecutableFinder()->find('sleep');
        self::assertNotNull($sleep);
        file_put_contents($this->bin.'/sleep', "#!/bin/sh\necho \$\$ >> \"\$RECORD/sleeps\"\nexec ".escapeshellarg($sleep)." \"\$@\"\n");
        chmod($this->bin.'/sleep', 0o755);
    }

    // A stand-in that reports itself only once in a session of its own, so the group kill misses it and it runs until the build returned, as a killed sleep still in its exit does; it has no time limit a slow build could outlast, and also ends once tearDown removes the folder or the test runner's process is gone or a zombie, because a failed test must leave nothing and a killed runner never reaches tearDown, and its parent may not reap it.
    private function givenSleepRecordsAProcessThatEndsOnlyAfterTheBuild(?int $runner = null): void
    {
        $runner ??= (int) getmypid();
        $sleep = escapeshellarg((string) new ExecutableFinder()->find('sleep'));
        file_put_contents($this->bin.'/stand-in', <<<'SH'
            #!/bin/sh
            echo $$ > "$RECORD/stand-in.$2"
            while [ ! -e "$RECORD/build-returned" ] && [ -d "$RECORD" ]; do
                case "$(sed -n 's/.*) \(.\).*/\1/p' "/proc/$3/stat" 2>/dev/null)" in
                    ''|Z|X) exit 0 ;;
                esac
                "$1" 0.05
            done
            SH);
        chmod($this->bin.'/stand-in', 0o755);
        $standIn = escapeshellarg($this->bin.'/stand-in');
        file_put_contents($this->bin.'/sleep', <<<SH
            #!/bin/sh
            setsid {$standIn} {$sleep} \$\$ {$runner} > /dev/null 2>&1 &
            until [ -s "\$RECORD/stand-in.\$\$" ]; do :; done
            cat "\$RECORD/stand-in.\$\$" >> "\$RECORD/sleeps"
            echo \$\$ >> "\$RECORD/sleeps"
            exec {$sleep} "\$@"
            SH);
        chmod($this->bin.'/sleep', 0o755);
    }

    /**
     * @return list<int>
     */
    private function recordedSleeps(): array
    {
        $recorded = file($this->history->folder.'/sleeps', FILE_IGNORE_NEW_LINES);

        return array_map(intval(...), false === $recorded ? [] : $recorded);
    }

    /**
     * @param list<int> $processes
     *
     * @return list<int>
     */
    private function stillRunningAfter(array $processes, int $seconds): array
    {
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        $running = array_values(array_filter($processes, $this->isRunning(...)));
        while ([] !== $running && hrtime(true) < $deadline) {
            usleep(20_000);
            $running = array_values(array_filter($running, $this->isRunning(...)));
        }

        return $running;
    }

    private function isRunning(int $process): bool
    {
        return $this->statShowsALiveProcess('/proc/'.$process.'/stat');
    }

    // One read and no check before it, because a process reaped between a check and the read would turn the read into a warning.
    private function statShowsALiveProcess(string $stat): bool
    {
        $state = @file_get_contents($stat);

        // A zombie counts as ended, because a container's first process may never reap what the killed watchdog left.
        return is_string($state) && '' !== $state && 'Z' !== substr($state, (int) strrpos($state, ')') + 2, 1);
    }

    private function thenTheBundleWasCut(Process $run): void
    {
        self::assertSame(0, $run->getExitCode(), $this->outputFile('build.log'));
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertFileDoesNotExist($this->output.'/handback.bundle.lock');
        self::assertStringContainsString(
            sprintf("no bundle is handed back: git bundle create was cut after %d seconds\n", $this->bundleTimeLimit),
            $this->outputFile('build.log'),
        );
    }

    private function givenGitLeavesAPartialBundleAndFails(): void
    {
        $git = (string) new ExecutableFinder()->find('git');
        file_put_contents($this->bin.'/git', <<<SH
            #!/bin/sh
            if [ "\$1" = bundle ]; then
                echo partial > "\$4"
                exit 128
            fi
            exec '{$git}' "\$@"
            SH);
        chmod($this->bin.'/git', 0o755);
    }

    private function thenTheRemainderWasLost(Process $run, string $reason): void
    {
        self::assertSame(RunBuildJob::REMAINDER_NOT_COLLECTED, $run->getExitCode());
        self::assertFileDoesNotExist($this->output.'/handback.bundle');
        self::assertFileDoesNotExist($this->output.'/remainder.json');
        self::assertStringEndsWith("REMAINDER.json is not handed back: {$reason}\n", $this->outputFile('build.log'));
    }

    // Only the given call fails or prints nothing, because the script hashes once before the session and once after it, and each side has a rule of its own.
    private function givenTheDigestFailsOnItsCall(int $call, int $status = 1): void
    {
        $digest = (string) new ExecutableFinder()->find('sha256sum');
        file_put_contents($this->bin.'/sha256sum', <<<SH
            #!/bin/sh
            echo call >> "\$RECORD/digests"
            if [ "\$(grep -c call "\$RECORD/digests")" -eq {$call} ]; then
                exit {$status}
            fi
            exec '{$digest}' "\$@"
            SH);
        chmod($this->bin.'/sha256sum', 0o755);
    }

    private function whenTheBuildRuns(string $branch, string $model, int $allowance = 600): Process
    {
        $run = new Process(
            ['/bin/sh', '-c', $this->preamble."\n".$this->scriptWithTheFixturesSystemFolders(), 'intakt-build', $this->source ?? $this->history->work, $this->prompt, $branch, $model, '7', (string) $allowance, $this->gates, $this->toolTimeLimit, ...$this->gateway],
            $this->startFolder,
            $this->environment(),
            timeout: $this->timeout,
        );
        $run->run();

        return $run;
    }

    private function scriptWithTheFixturesSystemFolders(): string
    {
        $line = "\nsystem_path=".self::SYSTEM_PATH."\n";
        $script = (string) file_get_contents(self::SCRIPT);
        self::assertSame(1, substr_count($script, $line), 'the script no longer sets its system folders in the form the test replaces');
        // The age test keeps a full second between reports because its command must reach the tool time limit.
        $pause = "\n            sleep 10\n        done\n";
        self::assertSame(1, substr_count($script, $pause), 'the script no longer pauses its progress reporter in the form the test replaces');
        $limit = "\nbundle_time_limit=".self::BUNDLE_TIME_LIMIT."\n";
        self::assertSame(1, substr_count($script, $limit), 'the script no longer sets its bundle time limit in the form the test replaces');

        return str_replace([$line, $pause, $limit], ["\nsystem_path=".($this->systemHead ?? $this->bin).':'.$this->systemPath."\n", "\n            sleep {$this->reportInterval}\n        done\n", "\nbundle_time_limit={$this->bundleTimeLimit}\n"], $script);
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(): array
    {
        // As the container sets them, and without the host's git variables, which would point git at another repository.
        $environment = [
            ...$this->image,
            'HOME' => $this->workName ?? $this->work,
            'TMPDIR' => $this->workName ?? $this->work,
            'INTAKT_JOB_OUTPUT' => $this->output,
            'PATH' => ($this->pathHead ?? $this->bin).':'.getenv('PATH'),
            'RECORD' => $this->history->folder,
            // Where the job mounts it at DeveloperPrompt::PRECHECK, which the test cannot write.
            'PRECHECK' => (string) realpath(self::PRECHECK),
            'INTAKT_GATE_SLOTS' => $this->inherited,
            'BASH_DEFAULT_TIMEOUT_MS' => $this->inheritedTimeout,
            'BASH_MAX_TIMEOUT_MS' => $this->inheritedTimeout,
        ];
        foreach (array_keys([...getenv(), ...$_ENV]) as $name) {
            if (is_string($name) && str_starts_with($name, 'GIT_')) {
                $environment[$name] = false;
            }
        }

        return $environment;
    }

    private function settingsArgument(): mixed
    {
        $arguments = explode("\n", trim((string) file_get_contents($this->history->folder.'/arguments')));
        $at = array_search('--settings', $arguments, true);
        self::assertIsInt($at);

        return json_decode($arguments[$at + 1] ?? '', true, flags: JSON_THROW_ON_ERROR);
    }

    private function outputFile(string $name): string
    {
        return (string) file_get_contents($this->output.'/'.$name);
    }

    private function fileAtTheBundlesHead(string $branch, string $path): string
    {
        $this->history->inMirror('fetch', '--quiet', $this->output.'/handback.bundle', 'refs/heads/'.$branch.':refs/heads/fetched');

        return $this->history->inMirror('show', 'refs/heads/fetched:'.$path)."\n";
    }

    /**
     * @return list<string>
     */
    private function processesNaming(string $folder): array
    {
        $named = [];
        foreach ((array) glob('/proc/[0-9]*/cmdline') as $file) {
            $line = @file_get_contents((string) $file);
            if (is_string($line) && str_contains($line, $folder)) {
                $named[] = (string) $file;
            }
        }

        return $named;
    }
}
