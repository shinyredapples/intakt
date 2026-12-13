<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\GateReport;
use Intakt\Gates\GateResult;
use Intakt\Gates\ProcessResult;
use Intakt\Gates\TestIdsLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GateReport::class)]
#[CoversClass(TestIdsLine::class)]
#[CoversClass(GateResult::class)]
#[UsesClass(ProcessResult::class)]
final class GateReportTestIdsTest extends TestCase
{
    private const string FAILING = '{"gate":"tests","ok":false,"findings":["sqlite: SampleTest::testA: message"],"omitted":0}';

    public function testAChildAskedForTestIdsKeepsItsLineAndTheIds(): void
    {
        $report = GateReport::fromChild('tests', new ProcessResult(1, self::FAILING."\n".'{"tests":["SampleTest::testA"]}'."\n", ''), TestIdsLine::Asked);

        self::assertSame(self::FAILING, $report->line);
        self::assertSame(['SampleTest::testA'], $report->tests);
        self::assertFalse($report->isPassing());
    }

    public function testAChildAskedForTestIdsThatPrintsOnlyItsLineFailsTheGate(): void
    {
        $passing = '{"gate":"cs","ok":true,"findings":[],"omitted":0}';

        $report = GateReport::fromChild('cs', new ProcessResult(0, $passing."\n", ''), TestIdsLine::Asked);

        self::assertFalse($report->isPassing());
        self::assertSame([], $report->tests);
    }

    public function testAnIdsLineWithAnythingButAListOfStringsFailsTheGate(): void
    {
        $passing = '{"gate":"cs","ok":true,"findings":[],"omitted":0}';

        foreach (['{"tests":[1]}', '{"tests":{"a":"b"}}', '{"tests":[],"note":"x"}', '{"tests": []}'] as $ids) {
            self::assertFalse(GateReport::fromChild('cs', new ProcessResult(0, $passing."\n".$ids."\n", ''), TestIdsLine::Asked)->isPassing(), $ids);
        }
    }

    public function testAChildNotAskedForTestIdsThatPrintsThemFailsTheGate(): void
    {
        $passing = '{"gate":"cs","ok":true,"findings":[],"omitted":0}';

        self::assertFalse(GateReport::fromChild('cs', new ProcessResult(0, $passing."\n".'{"tests":[]}'."\n", ''))->isPassing());
    }

    public function testTestIdsChangeNeitherTheGateLineNorTheWholeResult(): void
    {
        $plain = GateResult::withFindings('tests', ['sqlite: SampleTest::testA: message']);

        $withIds = $plain->withTests(['SampleTest::testA']);

        self::assertSame([$plain->toJson(), $plain->toFullJson()], [$withIds->toJson(), $withIds->toFullJson()]);
        self::assertSame('{"tests":["SampleTest::testA"]}', $withIds->toTestIdsJson());
    }

    public function testKeepingTheWholeResultKeepsTheTestIds(): void
    {
        $result = GateResult::withFindings('tests', ['sqlite: SampleTest::testA: message']);

        $report = GateReport::fromChild('tests', new ProcessResult(1, $result->toJson()."\n".'{"tests":["SampleTest::testA"]}'."\n", ''), TestIdsLine::Asked)->keeping($result->toFullJson());

        self::assertSame($result->toFullJson(), $report->kept);
        self::assertSame(['SampleTest::testA'], $report->tests);
    }
}
