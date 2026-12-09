<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use Intakt\Plugin\Forge\Contract\CiFeedback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiFeedback::class)]
final class CiFeedbackTest extends TestCase
{
    public function testAnExcerptIsTheTextTheDeveloperGets(): void
    {
        self::assertSame('error: one test failed', CiFeedback::excerpt(1, 'error: one test failed')->text());
    }

    public function testAWithheldLogGivesOneLineWithTheNumberOfFailedJobs(): void
    {
        self::assertSame(
            ['CI failed with 2 failed jobs; the log is withheld, because the workflow scan did not clear every job of this change.', 'CI failed with 1 failed job; the log is withheld, because the workflow scan did not clear every job of this change.'],
            [CiFeedback::withheld(2)->text(), CiFeedback::withheld(1)->text()],
        );
    }

    public function testNoFailedJobLeftGivesItsOwnLineInsteadOfZeroFailedJobs(): void
    {
        self::assertSame('CI failed, but no failed job of this head was found when its jobs were read, so there is no log to show.', CiFeedback::withheld(0)->text());
    }
}
