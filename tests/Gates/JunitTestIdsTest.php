<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\JunitTestIds;
use Intakt\Gates\PhpunitReport;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(JunitTestIds::class)]
#[CoversClass(PhpunitReport::class)]
final class JunitTestIdsTest extends SandboxTestCase
{
    // Because PHPUnit writes this log, the fixture keeps its shape: data sets nested in their own testsuite, the failure text repeating the header.
    private const string LOG = <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <testsuites>
          <testsuite name="SampleTest" tests="4" assertions="3" errors="1" failures="2" skipped="0" time="0.001299">
            <testsuite name="SampleTest::testFailsWithData" tests="2" assertions="2" errors="0" failures="2" skipped="0" time="0.000837">
              <testcase name="testFailsWithData with data set &quot;named row&quot;" line="8" class="SampleTest" classname="SampleTest" assertions="1" time="0.000516">
                <failure type="PHPUnit\Framework\AssertionFailedError">SampleTest::testFailsWithData with data set "named row"
        message a

        1) SampleTest::testPasses
        </failure>
              </testcase>
              <testcase name="testFailsWithData with data set #0" line="8" class="SampleTest" classname="SampleTest" assertions="1" time="0.000320">
                <failure type="PHPUnit\Framework\AssertionFailedError">SampleTest::testFailsWithData with data set #0
        message b

        1) SampleTest::testPasses
        </failure>
              </testcase>
            </testsuite>
            <testcase name="testPasses" line="9" class="SampleTest" classname="SampleTest" assertions="1" time="0.000218"/>
            <testcase name="testErrors" line="10" class="SampleTest" classname="SampleTest" assertions="0" time="0.000245">
              <error type="RuntimeException">SampleTest::testErrors
        RuntimeException: boom
        </error>
            </testcase>
          </testsuite>
        </testsuites>

        XML;

    public function testFailedDataProviderCasesAreNamedWithoutTheirDataAndAPassingTestNamedInTheirMessageIsNot(): void
    {
        $folder = $this->emptySandbox();
        $folder->write('junit.xml', self::LOG);

        $ids = PhpunitReport::testIds(JunitTestIds::failedIn([$folder->root.'/junit.xml', $folder->root.'/missing.xml']));

        self::assertSame(['SampleTest::testFailsWithData@named row', 'SampleTest::testFailsWithData#0', 'SampleTest::testErrors'], $ids);
    }

    public function testAFailureMessageLargerThanTenMebibytesKeepsEveryFailedTestOfTheLog(): void
    {
        $folder = $this->emptySandbox();
        $folder->write('junit.xml', <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <testsuites>
              <testsuite name="SampleTest" tests="2" assertions="0" errors="0" failures="2" skipped="0" time="0.001">
                <testcase name="testReportsLongDiagnostic" line="8" class="SampleTest" classname="SampleTest" assertions="0" time="0.001">
                  <failure type="PHPUnit\\Framework\\AssertionFailedError">{$this->longMessage()}</failure>
                </testcase>
                <testcase name="testReportsShortDiagnostic" line="9" class="SampleTest" classname="SampleTest" assertions="0" time="0.001">
                  <failure type="PHPUnit\\Framework\\AssertionFailedError">short</failure>
                </testcase>
              </testsuite>
            </testsuites>

            XML);

        $ids = PhpunitReport::testIds(JunitTestIds::failedIn([$folder->root.'/junit.xml']));

        self::assertSame(['SampleTest::testReportsLongDiagnostic', 'SampleTest::testReportsShortDiagnostic'], $ids);
    }

    private function longMessage(): string
    {
        return str_repeat('a', 11 * 1024 * 1024);
    }
}
