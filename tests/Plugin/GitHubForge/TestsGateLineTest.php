<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Gates\GateResult;
use Intakt\Gates\TestPasses;
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubMoments;
use Intakt\Plugin\GitHubForge\Infrastructure\LogMoment;
use Intakt\Plugin\GitHubForge\Infrastructure\LogStamps;
use Intakt\Plugin\GitHubForge\Infrastructure\TestsGateLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

// The log is text the change under test writes to, so each refused case is a line it could print.
#[CoversClass(TestsGateLine::class)]
#[UsesClass(CheckTestReport::class)]
#[UsesClass(SlowTestFile::class)]
#[UsesClass(LogStamps::class)]
#[UsesClass(LogMoment::class)]
#[UsesClass(GitHubMoments::class)]
#[UsesClass(GateResult::class)]
final class TestsGateLineTest extends TestCase
{
    public function testTheSlowestFilesAreReadInTheOrderTheGatePrintedThem(): void
    {
        $gate = GateResult::passed('tests')->withSlowest(['tests/Gates/GateTest.php' => 45.7224, 'tests/Core/Ledger/LedgerTest.php' => 12.0]);

        self::assertEquals(
            [new SlowTestFile('tests/Gates/GateTest.php', 45.722), new SlowTestFile('tests/Core/Ledger/LedgerTest.php', 12.0)],
            $this->reportIn(['{"gate":"cs","ok":true,"findings":[],"omitted":0}', $gate->toJson(), '{"result":"pass","failed":[]}'])?->slowest,
        );
    }

    public function testALineWithSlowestFilesAndWithoutANoteSaysTheGatesPassRan(): void
    {
        self::assertSame(GatesTestPass::Ran, $this->reportIn([GateResult::passed('tests')->withSlowest(['tests/ATest.php' => 1.5])->toJson()])?->gatesPass);
    }

    /**
     * @return iterable<string, array{string, GatesTestPass}>
     */
    public static function notesOfTheGate(): iterable
    {
        yield 'skipped' => ['SKIPPED_GATES_PASS', GatesTestPass::Skipped];
        yield 'left to another job' => ['GATES_PASS_LEFT', GatesTestPass::InAnotherJob];
    }

    // The note comes from the gate itself, so a changed wording fails here instead of turning every report into an unknown one.
    #[DataProvider('notesOfTheGate')]
    public function testTheNoteTheGateWritesSaysWhereTheGatesPassWent(string $constant, GatesTestPass $pass): void
    {
        $note = new ReflectionClassConstant(TestPasses::class, $constant)->getValue();
        self::assertIsString($note);

        $report = $this->reportIn([GateResult::passed('tests')->withSlowest(['tests/ATest.php' => 1.5])->noted($note)->toJson()]);

        self::assertEquals(new CheckTestReport([new SlowTestFile('tests/ATest.php', 1.5)], $pass), $report);
    }

    public function testAFailedGateStillNamesItsSlowestFiles(): void
    {
        $line = GateResult::withFindings('tests', ['sqlite tests/ATest.php: failed'])->withSlowest(['tests/ATest.php' => 1.5])->toJson();

        self::assertEquals([new SlowTestFile('tests/ATest.php', 1.5)], $this->reportIn([$line])?->slowest);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesThatDoNotTellThePass(): iterable
    {
        yield 'a gate that stopped before its tests' => ['{"gate":"tests","ok":false,"findings":["missing tool phpunit"],"omitted":0}'];
        yield 'another note' => ['{"gate":"tests","ok":true,"findings":[],"omitted":0,"note":"something else"}'];
        yield 'a note that is no text' => ['{"gate":"tests","ok":true,"findings":[],"omitted":0,"note":null}'];
    }

    #[DataProvider('linesThatDoNotTellThePass')]
    public function testALineThatDoesNotTellWhetherTheGatesPassRanLeavesItUnknown(string $line): void
    {
        self::assertEquals(new CheckTestReport([], GatesTestPass::Unknown), $this->reportIn([$line]));
    }

    public function testALogWithoutALineOfTheTestsGateGivesNoReport(): void
    {
        self::assertNull($this->reportIn(['{"gate":"cs","ok":true,"findings":[],"omitted":0}', '{"result":"pass","failed":[],"reused":true}']));
    }

    public function testASecondLineOfTheTestsGateFailsTheReadBecauseEitherMayBeForged(): void
    {
        $line = GateResult::passed('tests')->withSlowest(['tests/ATest.php' => 1.5])->toJson();

        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged more than one line of the tests gate.'));

        $this->reportIn([$line, $line]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedLines(): iterable
    {
        yield 'cut off' => ['{"gate":"tests","ok":true,"slowest":['];
        yield 'nested deeper than the gate writes' => ['{"gate":"tests","slowest":[{"file":["tests/ATest.php"],"seconds":1}]}'];
        yield 'an object of files' => ['{"gate":"tests","slowest":{"0":{"file":"tests/ATest.php","seconds":1}}}'];
        yield 'no list' => ['{"gate":"tests","slowest":null}'];
        yield 'an entry that is no object' => ['{"gate":"tests","slowest":["tests/ATest.php"]}'];
        yield 'eleven files' => ['{"gate":"tests","slowest":['.implode(',', array_fill(0, 11, '{"file":"tests/ATest.php","seconds":1}')).']}'];
    }

    #[DataProvider('malformedLines')]
    public function testAMalformedLineFailsTheRead(string $line): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->reportIn([$line]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secondGateFields(): iterable
    {
        yield 'another gate' => ['"gate":"cs"'];
        yield 'another gate under an escaped key' => ['"gate":"cs"'];
        yield 'no text' => ['"gate":null'];
    }

    // PHP keeps the last value of a repeated key, so the start of the line alone does not say whose line it is.
    #[DataProvider('secondGateFields')]
    public function testALineWhoseLastGateFieldIsNotTheTestsGateFailsTheRead(string $second): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a line of the tests gate that names another gate too.'));

        $this->reportIn(['{"gate":"tests",'.$second.',"slowest":[{"file":"tests/ATest.php","seconds":1}]}']);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function namesThatAreNoTestFile(): iterable
    {
        yield 'Markdown' => ['tests/A`[x](https://example.com)Test.php'];
        yield 'a mention' => ['tests/@someoneTest.php'];
        yield 'an HTML comment' => ['tests/<!-- marker -->Test.php'];
        yield 'a line break' => ["tests/ATest.php\n"];
        yield 'a path out of the tests' => ['tests/../ATest.php'];
        yield 'an absolute path' => ['/tests/ATest.php'];
        yield 'another folder' => ['src/A.php'];
        yield 'another file type' => ['tests/a.txt'];
        yield 'a name over the limit' => ['tests/'.str_repeat('a', 246).'.php'];
        yield 'a number' => [7];
    }

    #[DataProvider('namesThatAreNoTestFile')]
    public function testANameThatIsNoPlainTestPathFailsTheReadWithoutNamingIt(mixed $file): void
    {
        $this->expectExceptionObject(new ForgeReadFailed('GitHub logged a slowest test file without a plain test path and its seconds.'));

        $this->reportIn([$this->lineOf($file, '1.5')]);
    }

    public function testANameOfTwoHundredAndFiftyFiveCharactersIsRead(): void
    {
        $file = 'tests/'.str_repeat('a', 245).'.php';

        self::assertSame($file, $this->reportIn([$this->lineOf($file, '1.5')])?->slowest[0]->file);
    }

    public function testANameTheRedactorChangesFailsTheRead(): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->reportIn([$this->lineOf('tests/credentialTest.php', '1.5')]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secondsThatAreNoTime(): iterable
    {
        yield 'negative' => ['-0.1'];
        yield 'text' => ['"1.5"'];
        yield 'past every number' => ['1e999'];
        yield 'over a day' => ['86400.1'];
        yield 'missing' => ['null'];
    }

    #[DataProvider('secondsThatAreNoTime')]
    public function testSecondsThatNoTestFileCanTakeFailTheRead(string $seconds): void
    {
        $this->expectException(ForgeReadFailed::class);

        $this->reportIn([$this->lineOf('tests/ATest.php', $seconds)]);
    }

    /**
     * @return iterable<string, array{string, float}>
     */
    public static function secondsAtTheLimits(): iterable
    {
        yield 'none, as a whole number' => ['0', 0.0];
        yield 'a day' => ['86400.0', 86400.0];
    }

    #[DataProvider('secondsAtTheLimits')]
    public function testSecondsAtTheLimitsAreRead(string $seconds, float $read): void
    {
        self::assertSame($read, $this->reportIn([$this->lineOf('tests/ATest.php', $seconds)])?->slowest[0]->seconds);
    }

    private function lineOf(mixed $file, string $seconds): string
    {
        return sprintf('{"gate":"tests","ok":true,"findings":[],"omitted":0,"slowest":[{"file":%s,"seconds":%s}]}', json_encode($file, JSON_THROW_ON_ERROR), $seconds);
    }

    // Stamped, because GitHub puts a moment before every line of a job's log.
    /**
     * @param list<string> $lines
     */
    private function reportIn(array $lines): ?CheckTestReport
    {
        $redactor = self::createStub(Redactor::class);
        $redactor->method('redact')->willReturnCallback(static fn (string $text): string => str_replace('credential', '[redacted]', $text));

        return new TestsGateLine(new LogStamps(new GitHubMoments()), $redactor)->reportIn(array_map(static fn (string $line): string => '2026-11-02T09:25:00.1000000Z '.$line, $lines));
    }
}
