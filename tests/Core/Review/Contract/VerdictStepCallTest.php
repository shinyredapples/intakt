<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\SameCause;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictPath;
use Intakt\Core\Review\Contract\VerdictStepCall;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Contract\JsonSchema\Factory;

#[CoversClass(VerdictStepCall::class)]
#[UsesClass(DecidedFinding::class)]
#[UsesClass(Finding::class)]
#[UsesClass(SameCause::class)]
final class VerdictStepCallTest extends TestCase
{
    public function testAnUnreadableVerdictStepCallMarksEveryP1AndP2FindingAct(): void
    {
        $call = VerdictStepCall::everyBlockingFindingActs([$this->finding('a', Severity::P1), $this->finding('b', Severity::P2)]);

        self::assertEquals([new DecidedFinding('a', Mark::Act), new DecidedFinding('b', Mark::Act)], $call->marks);
    }

    public function testAnUnreadableVerdictStepCallMarksNoP3Finding(): void
    {
        $call = VerdictStepCall::everyBlockingFindingActs([$this->finding('a', Severity::P3), $this->finding('b', Severity::P2)]);

        self::assertEquals([new DecidedFinding('b', Mark::Act)], $call->marks);
    }

    public function testOnlyTheFallbackIsMarkedAsTheFallback(): void
    {
        self::assertTrue(VerdictStepCall::everyBlockingFindingActs([$this->finding('a', Severity::P1)])->fallback());
        self::assertFalse(new VerdictStepCall([new DecidedFinding('a', Mark::Act)])->fallback());
        self::assertTrue(VerdictStepCall::everyBlockingFindingActs([$this->finding('a', Severity::P1)])->withMarks([])->fallback());
    }

    public function testAFallbackVerdictStepCallStillRecordsTheModelPath(): void
    {
        self::assertSame(VerdictPath::Model, VerdictStepCall::everyBlockingFindingActs([$this->finding('a', Severity::P1)])->withMarks([])->path());
    }

    public function testAnAgreedVerdictStepCallRecordsThePlainCodePathAndKeepsItThroughWithMarks(): void
    {
        $agreed = VerdictStepCall::agreed([$this->finding('a', Severity::P1)], new SameCause());

        self::assertSame(VerdictPath::PlainCode, $agreed->path());
        self::assertSame(VerdictPath::PlainCode, $agreed->withMarks([])->path());
    }

    // The verdict step answers in this shape, so a flag a model could set must not be part of it.
    public function testTheAnswerSchemaHoldsOnlyTheMarks(): void
    {
        self::assertSame(['marks'], array_keys(new Factory()->buildProperties(VerdictStepCall::class)['properties'] ?? []));
    }

    private function finding(string $id, Severity $severity): Finding
    {
        return new Finding($id, $severity, null, null, null, 'Text.', FixableBy::Builder, false, null, null);
    }
}
