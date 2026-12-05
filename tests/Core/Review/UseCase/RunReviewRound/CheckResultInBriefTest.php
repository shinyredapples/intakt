<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\HandBack\Contract\CheckVerdict;
use Intakt\Core\HandBack\Contract\HeadCheckResult;
use Intakt\Core\HandBack\Contract\PassedGates;
use Intakt\Core\HandBack\Infrastructure\StoredCheckResults;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\RunReviewRound\HeadCheckOfRound;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Tests\Core\Review\SampleIdentity;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

#[Group('persistence')]
#[CoversClass(ReviewWithReviewerHandler::class)]
#[CoversClass(HeadCheckOfRound::class)]
#[UsesClass(ReviewBrief::class)]
#[UsesClass(ReviewRound::class)]
#[UsesClass(StoredCheckResults::class)]
#[UsesClass(HeadCheckResult::class)]
#[UsesClass(PassedGates::class)]
final class CheckResultInBriefTest extends KernelTestCase
{
    private RoundFixture $fixture;

    public function testARecordedPassingCheckForAHeadIsInTheBriefOfEveryReviewerOfThatHead(): void
    {
        $passed = $this->recordedFor(SampleIdentity::HEAD, CheckVerdict::Passed);

        $vendor = $this->reviewedAt(SampleIdentity::HEAD);

        self::assertEquals([$passed, $passed], $this->checksIn($vendor));
    }

    public function testACheckRecordedForOneHeadIsNotInTheBriefOfANewerHead(): void
    {
        $this->recordedFor(SampleIdentity::HEAD, CheckVerdict::Passed);
        $this->reviewedAt(SampleIdentity::HEAD);

        $vendor = $this->reviewedAt(SampleIdentity::NEW_HEAD);

        self::assertSame([null, null], $this->checksIn($vendor));
    }

    public function testAHeadWithoutARecordedCheckIsReviewedWithNoCheckInItsBrief(): void
    {
        $vendor = $this->reviewedAt(SampleIdentity::HEAD);

        self::assertSame(2, $vendor->calls);
        self::assertSame([null, null], $this->checksIn($vendor));
    }

    public function testAFailedCheckIsInTheBriefAndTheReviewStillRuns(): void
    {
        $failed = $this->recordedFor(SampleIdentity::HEAD, CheckVerdict::Failed);

        $vendor = $this->reviewedAt(SampleIdentity::HEAD);

        self::assertSame(2, $vendor->calls);
        self::assertEquals([$failed, $failed], $this->checksIn($vendor));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function recordedFor(string $head, CheckVerdict $verdict): HeadCheckResult
    {
        $result = new HeadCheckResult($verdict, 81234, new PassedGates('cs', 'phpstan'), 4211);
        $this->fixture->checkResults()->record($head, $result);

        return $result;
    }

    // Only the messages this round queued, so a second round's reviewers are not the first round's again.
    private function reviewedAt(string $head): VerdictPerRole
    {
        $queued = count($this->fixture->bus->messages);
        $this->fixture->startAtHead(RoundFixture::CHANGE, $head);
        $vendor = new VerdictPerRole();

        foreach (array_slice($this->fixture->bus->messages, $queued) as $message) {
            $this->fixture->deliver($message, $vendor);
        }

        return $vendor;
    }

    /**
     * @return list<?HeadCheckResult>
     */
    private function checksIn(VerdictPerRole $vendor): array
    {
        return array_values(array_map(static fn (ReviewBrief $brief): ?HeadCheckResult => $brief->check, $vendor->briefs));
    }
}
