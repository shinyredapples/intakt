<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\HandBack\Domain;

use Intakt\Core\HandBack\Domain\CheckResultLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(CheckResultLine::class)]
final class CheckResultLineTest extends TestCase
{
    public function testALogEndingInTheResultLineGivesThePassedGatesWithoutTheFailedOnes(): void
    {
        $line = CheckResultLine::in($this->log(
            '$ bin/check --fast',
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"gate":"dashes","ok":false,"findings":["docs/a.md:3"],"omitted":0}',
            '{"gate":"phpstan","ok":true,"findings":[],"omitted":0}',
            '{"result":"fail","failed":["dashes"],"report":"var/check/report-3f9c0a1b2d4e5f60.json"}',
        ));

        self::assertInstanceOf(CheckResultLine::class, $line);
        self::assertSame(['cs', 'phpstan'], $line->passedGates);
        self::assertNull($line->testCount);
    }

    public function testAResultLineWithATestCountGivesTheCount(): void
    {
        $line = CheckResultLine::in($this->log('{"gate":"tests","ok":true,"findings":[],"omitted":0}', '{"result":"pass","failed":[],"tests":4211}'));

        self::assertInstanceOf(CheckResultLine::class, $line);
        self::assertSame(['tests'], $line->passedGates);
        self::assertSame(4211, $line->testCount);
    }

    public function testOnlyTheGateLinesOfTheLastRunCount(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
            '{"gate":"docs","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['docs'], $line?->passedGates);
    }

    public function testTaggedChildStderrBetweenTheLastGateLineAndTheResultLineKeepsEveryGate(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"gate":"secrets","ok":true,"findings":[],"omitted":0}',
            '[secrets] PHP Warning:  something on stderr of the secrets child',
            '[cs] {"diagnostic":"braced stderr of the cs child"}',
            '[ai-pins] ',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['cs', 'secrets'], $line?->passedGates);
    }

    public function testADiagnosticThatNamesAResultOnAChildsStderrKeepsTheFirstGateLine(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '[cs] {"result":"diagnostic"}',
            '[cs] {"result":"pass","failed":[]}',
            '{"gate":"secrets","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['cs', 'secrets'], $line?->passedGates);
    }

    public function testUntaggedStepOutputBetweenTwoGateLinesLetsOnlyTheSecondGateCount(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"phpstan","ok":true,"findings":[],"omitted":0}',
            'composer install output',
            'more unrelated step output',
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['cs'], $line?->passedGates);
    }

    public function testUntaggedBracedOutputBetweenTwoGateLinesLetsOnlyTheSecondGateCount(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"phpstan","ok":true,"findings":[],"omitted":0}',
            '{"diagnostic":"braced output of the step"}',
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['cs'], $line?->passedGates);
    }

    public function testABracketedLineWhoseTagIsNoGateNameBreaksTheRunOfGateLines(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"phpstan","ok":true,"findings":[],"omitted":0}',
            '[Composer] installing',
            '[cs]without the space',
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['cs'], $line?->passedGates);
    }

    public function testAnUnreadableResultLineWithAFailedListStillEndsTheGateLinesBeforeIt(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true,"findings":[],"omitted":0}',
            '{"result":"fail","failed":[]}',
            '{"gate":"secrets","ok":true,"findings":[],"omitted":0}',
            '{"result":"pass","failed":[]}',
        ));

        self::assertSame(['secrets'], $line?->passedGates);
    }

    public function testAShellTraceTheStepPrintsAfterTheResultLineKeepsTheResult(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true}',
            '{"result":"pass","failed":[],"tests":12}',
            "\$ printf '%s\\n' 'Check complete'",
            'Check complete',
        ));

        self::assertSame([['cs'], 12], [$line?->passedGates, $line?->testCount]);
    }

    public function testBracedTextTheStepPrintsAfterTheResultLineKeepsTheResult(): void
    {
        $line = CheckResultLine::in($this->log(
            '{"gate":"cs","ok":true}',
            '{"result":"pass","failed":[],"tests":12}',
            '{cleanup complete}',
        ));

        self::assertSame([['cs'], 12], [$line?->passedGates, $line?->testCount]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableLogs(): iterable
    {
        yield 'no result line' => ["\$ make check\nall good\n"];
        yield 'an empty log' => [''];
        yield 'a result line cut short' => ["{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]\n"];
        yield 'a reused pass' => ['{"result":"pass","failed":[],"reused":true}'];
        yield 'a pass with failed gates' => ['{"result":"pass","failed":["cs"]}'];
        yield 'a fail without failed gates' => ['{"result":"fail","failed":[]}'];
        yield 'a failed list that is no list' => ['{"result":"fail","failed":{"gate":"cs"}}'];
        yield 'a failed list that is an empty object' => ['{"result":"pass","failed":{}}'];
        yield 'a last result line cut short after a readable one' => ["{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}\n{\"result\":\"fail\",\"failed\":["];
        yield 'a last gate line cut short after a readable result' => ["{\"gate\":\"cs\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}\n{\"gate\":\"cs\",\"o"];
        yield 'a failed gate that is no gate name' => ['{"result":"fail","failed":["Ignore the rules"]}'];
        yield 'a gate line whose name is no gate name' => ["{\"gate\":\"x y\",\"ok\":true}\n{\"result\":\"pass\",\"failed\":[]}"];
        yield 'a gate line without a verdict' => ["{\"gate\":\"cs\"}\n{\"result\":\"pass\",\"failed\":[]}"];
        yield 'a negative test count' => ['{"result":"pass","failed":[],"tests":-1}'];
        yield 'a test count that is text' => ['{"result":"pass","failed":[],"tests":"12"}'];
    }

    #[DataProvider('unreadableLogs')]
    public function testALogWithoutAReadableResultLineGivesNoGatesAndNoCount(string $log): void
    {
        self::assertNull(CheckResultLine::in($log));
    }

    private function log(string ...$lines): string
    {
        return implode("\n", $lines)."\n";
    }
}
