<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Outage\Contract\OutageStatus;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerAdmission;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

// The deploy closes admission under the same lock, so a reviewer admitted before the closure is running by the time the deploy looks for idle.
#[Group('persistence')]
#[CoversClass(ReviewerAdmission::class)]
#[CoversClass(ReviewWithReviewerHandler::class)]
final class ReviewerAdmissionLockTest extends KernelTestCase
{
    public function testAReviewerIsAdmittedUnderTheAdmissionLockAndReviewsOutsideIt(): void
    {
        $seen = [];
        $gate = self::createStub(OutageStatus::class);
        $fixture = new RoundFixture(self::getContainer(), startGate: $gate);
        $gate->method('isOffline')->willReturnCallback(static function () use (&$seen, $fixture): bool {
            $seen['admission'] = $fixture->admissionHeld();

            return false;
        });
        $round = $fixture->start(1);
        $vendor = self::createStub(Vendor::class);
        $vendor->method('review')->willReturnCallback(static function () use (&$seen, $fixture): VendorReview {
            $seen['review'] = $fixture->admissionHeld();

            return new VendorReview(new Verdict(Decision::Approve, [], [], []));
        });

        $fixture->deliver($fixture->bus->messages[0], $vendor);

        self::assertSame(['admission' => true, 'review' => false], $seen);
        self::assertSame(ReviewerState::Verdict, $fixture->round($round->id()->toRfc4122())->reviewers()[0]->state());
        self::assertFalse($fixture->admissionHeld());
    }
}
