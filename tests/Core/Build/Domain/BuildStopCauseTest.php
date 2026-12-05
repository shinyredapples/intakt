<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Build\Domain\BuildStopCause;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildStopCause::class)]
final class BuildStopCauseTest extends TestCase
{
    #[TestWith([BuildStopCause::NoProgress, OutcomeCause::NoProgress])]
    #[TestWith([BuildStopCause::RunawayCeiling, OutcomeCause::Ceiling])]
    #[TestWith([BuildStopCause::PerTaskTotal, OutcomeCause::Ceiling])]
    public function testEveryStopCauseNamesTheOutcomeCauseItRecords(BuildStopCause $stop, OutcomeCause $cause): void
    {
        self::assertSame($cause, $stop->outcomeCause());
    }
}
