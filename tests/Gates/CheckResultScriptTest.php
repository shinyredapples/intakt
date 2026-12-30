<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\ProcessResult;
use Intakt\Gates\ProcessRunner;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

#[CoversNothing]
final class CheckResultScriptTest extends SandboxTestCase
{
    private const string SCRIPT = __DIR__.'/../../bin/check-result';
    private const string GATE_NAMES = __DIR__.'/../../config/gates/gate-names.txt';
    private const int REPORT_LIMIT = 65536;
    private const int SECONDS_PER_RUN = 10;
    private const string KEPT_TEST = 'Intakt\Tests\Gates\SampleTest::testOne';
    private const string KEPT_TEST_JSON = 'Intakt\\\\Tests\\\\Gates\\\\SampleTest::testOne';
    private const array RUN = [
        'schema' => 1,
        'run_id' => 4242,
        'run_attempt' => 2,
        'head_sha' => '0123456789abcdef0123456789abcdef01234567',
        'head_tree' => '89abcdef0123456789abcdef0123456789abcdef',
    ];

    public function testAWellFormedReportKeepsEveryGateAndTestWithTheRunIdentityFromTheMetadata(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $run = $this->parse($sandbox);

        self::assertSame(0, $run->exitCode, $run->errors);
        self::assertSame([...self::RUN, 'failed_gates' => ['phpstan', 'tests'], 'failed_tests' => [
            'Intakt\Tests\Core\Review\ReviewTest::testAReviewEndsWithAVerdict',
            'Intakt\Tests\Gates\SampleTest::testReportsAnAssertionFailure',
        ], 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testTheSummaryIsATableOfTheResultFieldsAlone(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $this->parse($sandbox);

        self::assertSame(<<<'MD'
            | Field | Value |
            | --- | --- |
            | schema | 1 |
            | run_id | 4242 |
            | run_attempt | 2 |
            | head_sha | `0123456789abcdef0123456789abcdef01234567` |
            | head_tree | `89abcdef0123456789abcdef0123456789abcdef` |
            | failed_gates | `phpstan`, `tests` |
            | failed_tests | `Intakt\Tests\Core\Review\ReviewTest::testAReviewEndsWithAVerdict`, `Intakt\Tests\Gates\SampleTest::testReportsAnAssertionFailure` |
            | truncated | false |
            | unparsed | false |

            MD, file_get_contents($sandbox->root.'/out/summary.md'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function reportsWithAValueToDrop(): iterable
    {
        $credential = 'ghp_'.str_repeat('Xq7k', 9);

        yield 'a log line among the test ids' => [self::report(['tests'], [self::KEPT_TEST, 'PHP Fatal error:  Allowed memory size exhausted in src/Kernel.php on line 12']), 'Allowed memory'];
        yield 'a log line among the gates' => [self::report(['tests', '[2026-12-12T10:00:00Z] gate tests failed'], [self::KEPT_TEST]), 'gate tests failed'];
        yield 'a credential-shaped string among the test ids' => [self::report(['tests'], [self::KEPT_TEST, $credential]), $credential];
        yield 'a credential-shaped string among the gates' => [self::report(['tests', $credential], [self::KEPT_TEST]), $credential];
        yield 'an unknown gate' => [self::report(['tests', 'deploy'], [self::KEPT_TEST]), 'deploy'];
        yield 'a test id of 161 characters' => [self::report(['tests'], [self::KEPT_TEST, 'A::'.str_repeat('b', 158)]), str_repeat('b', 158)];
        yield 'a test id without a method' => [self::report(['tests'], [self::KEPT_TEST, 'Intakt\Tests\Gates\OtherTest']), 'OtherTest'];
        yield 'a test id with a space' => [self::report(['tests'], [self::KEPT_TEST, 'Intakt\Tests\OtherTest::testOne with data set #0']), 'data set'];
        yield 'a test id followed by a second line' => [self::report(['tests'], [self::KEPT_TEST, "A::b\nC::d"]), 'C::d'];
        yield 'a key beside the two lists' => [[...self::report(['tests'], [self::KEPT_TEST]), 'head_tree' => 'fedcba9876543210fedcba9876543210fedcba98'], 'fedcba98'];
        yield 'a number among the gates' => [self::report(['tests', 99999], [self::KEPT_TEST]), '99999'];
        yield 'a number among the test ids' => [self::report(['tests'], [98765, self::KEPT_TEST]), '98765'];
        yield 'an escaped replacement character among the test ids' => [self::report(['tests'], ["\u{FFFD}", self::KEPT_TEST]), "\u{FFFD}"];
        yield 'a credential marker inside a test id of valid shape' => [self::report(['tests'], [self::KEPT_TEST, 'A::'.$credential]), $credential];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reportTextsWithAnEntryToDrop(): iterable
    {
        yield 'a literal replacement character among the test ids' => ["{\"failed\":[\"tests\"],\"tests\":[\"\u{FFFD}\",\"".self::KEPT_TEST_JSON.'"]}'];
        yield 'a literal replacement character among the gates' => ["{\"failed\":[\"\u{FFFD}\",\"tests\"],\"tests\":[\"".self::KEPT_TEST_JSON.'"]}'];
        yield 'a fraction with an exponent among the test ids' => ['{"failed":["tests"],"tests":[-0.5e+3,"'.self::KEPT_TEST_JSON.'"]}'];
    }

    #[DataProvider('reportTextsWithAnEntryToDrop')]
    public function testAnInvalidEntryOfValidJsonIsDroppedAndTheAllowlistedEntriesAreKept(string $contents): void
    {
        $sandbox = $this->sandboxWithReport($contents);

        $run = $this->parse($sandbox);

        self::assertSame(0, $run->exitCode, $run->errors);
        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [self::KEPT_TEST], 'truncated' => false, 'unparsed' => true], $this->resultIn($sandbox));
        self::assertStringNotContainsString("\u{FFFD}", (string) file_get_contents($sandbox->root.'/out/summary.md'));
    }

    /**
     * @param array<string, mixed> $report
     */
    #[DataProvider('reportsWithAValueToDrop')]
    public function testAValueOutsideTheAllowlistIsDroppedAndMarksTheReportUnparsed(array $report, string $dropped): void
    {
        $sandbox = $this->sandboxWithReport($this->json($report));

        $run = $this->parse($sandbox);

        self::assertSame(0, $run->exitCode, $run->errors);
        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [self::KEPT_TEST], 'truncated' => false, 'unparsed' => true], $this->resultIn($sandbox));
        self::assertStringNotContainsString($dropped, (string) file_get_contents($sandbox->root.'/out/summary.md'));
    }

    public function testATestIdOf160CharactersIsKept(): void
    {
        $id = 'Intakt\Tests\Gates\SampleTest::test'.str_repeat('a', 125);
        $sandbox = $this->sandboxWithReport($this->json(self::report(['tests'], [$id])));

        $this->parse($sandbox);

        self::assertSame(160, strlen($id));
        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [$id], 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testATestIdThatHoldsACredentialMarkerInAnotherCaseOrWithoutItsSeparatorIsKept(): void
    {
        $id = 'Intakt\Tests\Gates\DiskTest::testGhpAkiaSkGlpat_akia';
        $sandbox = $this->sandboxWithReport($this->json(self::report(['tests'], [$id])));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [$id], 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testSixGatesAndTwentyOneTestIdsKeepTheFirstFiveAndTwentyAndMarkTheResultTruncated(): void
    {
        $gates = $this->gateNames(6);
        $tests = $this->testIds(21);
        $sandbox = $this->sandboxWithReport($this->json(self::report($gates, $tests)));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => array_slice($gates, 0, 5), 'failed_tests' => array_slice($tests, 0, 20), 'truncated' => true, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testFiveGatesAndTwentyTestIdsAreAllKeptUntruncated(): void
    {
        $gates = $this->gateNames(5);
        $tests = $this->testIds(20);
        $sandbox = $this->sandboxWithReport($this->json(self::report($gates, $tests)));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => $gates, 'failed_tests' => $tests, 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testInvalidValuesDoNotTakeTheSlotsOfValidOnes(): void
    {
        $gates = $this->gateNames(5);
        $sandbox = $this->sandboxWithReport($this->json(self::report(['deploy', ...$gates], ['not an id', ...$this->testIds(20)])));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => $gates, 'failed_tests' => $this->testIds(20), 'truncated' => false, 'unparsed' => true], $this->resultIn($sandbox));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reportsThatAreNoReport(): iterable
    {
        yield 'a log line instead of JSON' => ["PHP Warning:  Undefined variable \$failed in config/gates/src/CheckCommand.php on line 9\n"];
        yield 'JSON with text after it' => ['{"failed":["tests"],"tests":[]} trailing'];
        yield 'an empty file' => [''];
        yield 'JSON null' => ['null'];
        yield 'a list instead of an object' => ['["tests"]'];
        yield 'gates that are not a list' => ['{"failed":"tests","tests":[]}'];
        yield 'no test ids' => ['{"failed":["tests"]}'];
        yield 'NaN among the test ids' => ['{"failed":["tests"],"tests":[NaN]}'];
        yield 'Infinity among the gates' => ['{"failed":["tests",Infinity],"tests":[]}'];
        yield 'a number with a leading zero' => ['{"failed":["tests"],"tests":[01]}'];
        yield 'a plus sign before a number' => ['{"failed":["tests"],"tests":[+1]}'];
        yield 'a fraction without a leading digit' => ['{"failed":["tests"],"tests":[.5]}'];
        yield 'a fraction without digits after the point' => ['{"failed":["tests"],"tests":[1.]}'];
        yield 'NaN under an earlier key of the same name' => ['{"failed":[NaN],"failed":["tests"],"tests":["A::b"]}'];
        yield 'a leading zero under an earlier key of the same name' => ['{"failed":[01],"failed":["tests"],"tests":["A::b"]}'];
        yield 'the same key twice' => ['{"failed":["phpstan"],"failed":["tests"],"tests":["A::b"]}'];
        yield 'a comma after the last test id' => ['{"failed":["tests"],"tests":["A::b",]}'];
        yield 'a second JSON value after the report' => ['{"failed":[],"tests":[]}{"failed":["tests"],"tests":["A::b"]}'];
        yield 'a byte order mark' => ["\u{FEFF}{\"failed\":[\"tests\"],\"tests\":[\"A::b\"]}"];
        yield 'a raw line break inside a test id' => ["{\"failed\":[\"tests\"],\"tests\":[\"A::b\nC::d\"]}"];
        yield 'an invalid UTF-8 byte' => ["{\"failed\":[\"tests\"],\"tests\":[\"\xff\"]}"];
        yield 'a cut four-byte UTF-8 sequence' => ["{\"failed\":[\"tests\"],\"tests\":[\"\xf0\x9f\x98\"]}"];
        yield 'invalid UTF-8 beside a valid test id' => ["{\"failed\":[\"tests\"],\"tests\":[\"\xff\",\"A::b\"]}"];
    }

    public function testARepeatedGateOrTestIdIsKeptOnceBeforeTheLimitsApply(): void
    {
        $sandbox = $this->sandboxWithReport($this->json(self::report(array_fill(0, 6, 'tests'), array_fill(0, 21, self::KEPT_TEST))));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [self::KEPT_TEST], 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testAnEmptyOutputFolderStopsBeforeAnyFileIsRemoved(): void
    {
        $sandbox = $this->sandboxWith('check-result');
        $sandbox->write('fake/rm', "#!/bin/sh\nprintf '%s\\n' \"\$@\" >> \"\${0%/rm}/removed\"\n");
        chmod($sandbox->root.'/fake/rm', 0o755);
        $command = implode(' ', array_map(escapeshellarg(...), [self::SCRIPT, $sandbox->root.'/report.json', $sandbox->root.'/run.json', self::GATE_NAMES, '']));

        $run = $sandbox->runScript($command, ['PATH' => $sandbox->root.'/fake:'.getenv('PATH')]);

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString('the output folder is empty', $run->errors);
        self::assertFileDoesNotExist($sandbox->root.'/fake/removed');
    }

    public function testARelativeOutputFolderThatStartsWithADashGetsBothFiles(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $run = $this->script($sandbox, $sandbox->root.'/report.json', $sandbox->root.'/run.json', self::GATE_NAMES, '-out');

        self::assertSame(0, $run->exitCode, $run->errors);
        self::assertStringStartsWith("| Field | Value |\n| --- | --- |\n| schema | 1 |\n", (string) file_get_contents($sandbox->root.'/-out/summary.md'));
        self::assertFileExists($sandbox->root.'/-out/check-result.json');
    }

    #[DataProvider('reportsThatAreNoReport')]
    public function testAReportThatIsNotTheRawReportGivesNoGatesAndNoTests(string $contents): void
    {
        $sandbox = $this->sandboxWithReport($contents);

        $run = $this->parse($sandbox);

        self::assertSame(0, $run->exitCode, $run->errors);
        self::assertSame($this->unparsed(), $this->resultIn($sandbox));
    }

    public function testAMissingReportGivesNoGatesAndNoTests(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $this->parse($sandbox, 'missing.json');

        self::assertSame($this->unparsed(), $this->resultIn($sandbox));
    }

    public function testAFolderInPlaceOfTheReportGivesNoGatesAndNoTests(): void
    {
        $sandbox = $this->sandboxWith('check-result');
        mkdir($sandbox->root.'/folder.json');

        $this->parse($sandbox, 'folder.json');

        self::assertSame($this->unparsed(), $this->resultIn($sandbox));
    }

    public function testAnUnreadableReportGivesNoGatesAndNoTests(): void
    {
        $this->skipWhenPermissionsAreIgnored();
        $sandbox = $this->sandboxWith('check-result');
        chmod($sandbox->root.'/report.json', 0o000);

        $this->parse($sandbox);

        self::assertSame($this->unparsed(), $this->resultIn($sandbox));
    }

    public function testAReportOf64KibIsRead(): void
    {
        $sandbox = $this->sandboxWithReport(str_pad('{"failed":["tests"],"tests":[]}', self::REPORT_LIMIT));

        $this->parse($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => ['tests'], 'failed_tests' => [], 'truncated' => false, 'unparsed' => false], $this->resultIn($sandbox));
    }

    public function testAReportOneByteOver64KibGivesNoGatesAndNoTests(): void
    {
        $sandbox = $this->sandboxWithReport(str_pad('{"failed":["tests"],"tests":[]}', self::REPORT_LIMIT + 1));

        $this->parse($sandbox);

        self::assertSame($this->unparsed(), $this->resultIn($sandbox));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function runsThatAreNoRun(): iterable
    {
        yield 'no tree' => ['{"id":4242,"run_attempt":2,"head_sha":"0123456789abcdef0123456789abcdef01234567"}', '0123456789abcdef'];
        yield 'a head that is no commit id' => ['{"id":4242,"run_attempt":2,"head_sha":"main; rm -rf /","head_commit":{"tree_id":"89abcdef0123456789abcdef0123456789abcdef"}}', 'rm -rf'];
        yield 'a run id that is text' => ['{"id":"4242 attempt","run_attempt":2,"head_sha":"0123456789abcdef0123456789abcdef01234567","head_commit":{"tree_id":"89abcdef0123456789abcdef0123456789abcdef"}}', '4242 attempt'];
        yield 'a run attempt of zero' => ['{"id":4242,"run_attempt":0,"head_sha":"0123456789abcdef0123456789abcdef01234567","head_commit":{"tree_id":"89abcdef0123456789abcdef0123456789abcdef"}}', '89abcdef'];
        yield 'a run attempt just above a whole number' => ['{"id":4242,"run_attempt":2.000000000000000000001,"head_sha":"0123456789abcdef0123456789abcdef01234567","head_commit":{"tree_id":"89abcdef0123456789abcdef0123456789abcdef"}}', '2.0000'];
        yield 'a run id with a fraction' => ['{"id":4242.5,"run_attempt":2,"head_sha":"0123456789abcdef0123456789abcdef01234567","head_commit":{"tree_id":"89abcdef0123456789abcdef0123456789abcdef"}}', '4242.5'];
        yield 'an error page instead of JSON' => ['<html>Bad gateway from the proxy</html>', 'Bad gateway'];
    }

    #[DataProvider('runsThatAreNoRun')]
    public function testRunMetadataThatNamesNoRunStopsWithoutAResult(string $metadata, string $quoted): void
    {
        $sandbox = $this->sandboxWith('check-result');
        $sandbox->write('run.json', $metadata);

        $run = $this->parse($sandbox);

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString('the run metadata names no run', $run->errors);
        self::assertStringNotContainsString($quoted, $run->errors.$run->output);
        self::assertFileDoesNotExist($sandbox->root.'/out/check-result.json');
        self::assertFileDoesNotExist($sandbox->root.'/out/summary.md');
    }

    public function testAMissingGateListStopsWithoutAResult(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $run = $this->script($sandbox, $sandbox->root.'/report.json', $sandbox->root.'/run.json', $sandbox->root.'/gate-names.txt', $sandbox->root.'/out');

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString('the gate list cannot be read', $run->errors);
        self::assertFileDoesNotExist($sandbox->root.'/out/check-result.json');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputsThatStopARun(): iterable
    {
        yield 'a missing gate list' => ['gate-names.txt', 'the gate list cannot be read'];
        yield 'missing run metadata' => ['run.json', 'the run metadata names no run'];
    }

    #[DataProvider('inputsThatStopARun')]
    public function testARunThatStopsRemovesTheResultOfAnEarlierRunInTheSameFolder(string $missing, string $error): void
    {
        $sandbox = $this->sandboxWith('check-result');
        $sandbox->write('gate-names.txt', (string) file_get_contents(self::GATE_NAMES));
        $arguments = [$sandbox->root.'/report.json', $sandbox->root.'/run.json', $sandbox->root.'/gate-names.txt', $sandbox->root.'/out'];
        self::assertSame(0, $this->script($sandbox, ...$arguments)->exitCode);
        unlink($sandbox->root.'/'.$missing);

        $run = $this->script($sandbox, ...$arguments);

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString($error, $run->errors);
        self::assertFileDoesNotExist($sandbox->root.'/out/check-result.json');
        self::assertFileDoesNotExist($sandbox->root.'/out/summary.md');
    }

    public function testWithoutIconvTheRunStopsWithoutAResult(): void
    {
        $sandbox = $this->sandboxWith('check-result');
        $sandbox->write('tools/.keep', '');
        foreach (['bash', 'jq', 'wc', 'tr', 'mkdir', 'rm'] as $tool) {
            $path = trim((string) shell_exec('command -v '.$tool));
            self::assertNotSame('', $path, $tool);
            symlink($path, $sandbox->root.'/tools/'.$tool);
        }
        $command = implode(' ', array_map(escapeshellarg(...), [self::SCRIPT, $sandbox->root.'/report.json', $sandbox->root.'/run.json', self::GATE_NAMES, $sandbox->root.'/out']));

        $run = $sandbox->runScript($command, ['PATH' => $sandbox->root.'/tools']);

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString('iconv is missing', $run->errors);
        self::assertFileDoesNotExist($sandbox->root.'/out/check-result.json');
    }

    public function testSeveralReportsGiveOneResultUnderTheSameLimits(): void
    {
        $sandbox = $this->sandboxWithReport($this->json(['failed' => $this->gateNames(4), 'tests' => ['A::a']]));
        $sandbox->write('second.json', $this->json(['failed' => $this->gateNames(6), 'tests' => ['B::b', 'A::a']]));

        $this->parseWithASecondReport($sandbox);

        self::assertSame([...self::RUN, 'failed_gates' => $this->gateNames(5), 'failed_tests' => ['A::a', 'B::b'], 'truncated' => true, 'unparsed' => false], $this->resultIn($sandbox));
    }

    // The same key twice shows that each report is checked before they are joined, because a join would keep the last one alone.
    #[TestWith([null])]
    #[TestWith(['{"failed":["cs"],"failed":[],"tests":[]}'])]
    public function testASecondReportThatCannotBeReadKeepsTheFirstAndSaysUnparsed(?string $second): void
    {
        $sandbox = $this->sandboxWithReport('{"failed":["tests"],"tests":[]}');
        if (null !== $second) {
            $sandbox->write('second.json', $second);
        }

        $this->parseWithASecondReport($sandbox);

        self::assertSame([...$this->unparsed(), 'failed_gates' => ['tests']], $this->resultIn($sandbox));
    }

    public function testTheScriptTakesAtLeastFourArguments(): void
    {
        $sandbox = $this->sandboxWith('check-result');

        $run = $this->script($sandbox, $sandbox->root.'/report.json', $sandbox->root.'/run.json', self::GATE_NAMES);

        self::assertSame(2, $run->exitCode);
        self::assertStringContainsString('usage: bin/check-result', $run->errors);
    }

    /**
     * @param list<mixed> $failed
     * @param list<mixed> $tests
     *
     * @return array<string, mixed>
     */
    private static function report(array $failed, array $tests): array
    {
        return ['failed' => $failed, 'tests' => $tests];
    }

    /**
     * @param array<string, mixed> $value
     */
    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function sandboxWithReport(string $contents): Sandbox
    {
        $sandbox = $this->sandboxWith('check-result');
        $sandbox->write('report.json', $contents);

        return $sandbox;
    }

    private function parseWithASecondReport(Sandbox $sandbox): void
    {
        $run = $this->script($sandbox, $sandbox->root.'/report.json', $sandbox->root.'/run.json', self::GATE_NAMES, $sandbox->root.'/out', $sandbox->root.'/second.json');

        self::assertSame(0, $run->exitCode, $run->errors);
    }

    private function parse(Sandbox $sandbox, string $report = 'report.json'): ProcessResult
    {
        return $this->script($sandbox, $sandbox->root.'/'.$report, $sandbox->root.'/run.json', self::GATE_NAMES, $sandbox->root.'/out');
    }

    // Because the runner's default limit is an hour, a stalled run would hold the CI job until GitHub cancels it; this limit turns it into a failing test within seconds.
    private function script(Sandbox $sandbox, string ...$arguments): ProcessResult
    {
        return new ProcessRunner()->runConcurrently(['script' => [[self::SCRIPT, ...array_values($arguments)], []]], $sandbox->root, self::SECONDS_PER_RUN)['script'];
    }

    /**
     * @return array<mixed>
     */
    private function resultIn(Sandbox $sandbox): array
    {
        $file = $sandbox->root.'/out/check-result.json';
        self::assertFileExists($file);
        $result = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function unparsed(): array
    {
        return [...self::RUN, 'failed_gates' => [], 'failed_tests' => [], 'truncated' => false, 'unparsed' => true];
    }

    /**
     * @return list<string>
     */
    private function gateNames(int $count): array
    {
        $names = file(self::GATE_NAMES, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($names);

        return array_slice($names, 0, $count);
    }

    /**
     * @return list<string>
     */
    private function testIds(int $count): array
    {
        return array_map(static fn (int $number): string => 'Intakt\Tests\Gates\SampleTest::testNumber'.$number, range(1, $count));
    }
}
