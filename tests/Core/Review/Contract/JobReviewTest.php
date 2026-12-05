<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\JobReview;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Plugin\Forge\Contract\CommitId;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(JobReview::class)]
#[UsesClass(CommitId::class)]
final class JobReviewTest extends TestCase
{
    public function testAJobIsCappedAtTheLongestLimit(): void
    {
        self::assertSame([JobReview::LONGEST_SECONDS, 1], [$this->job()->within(JobReview::LONGEST_SECONDS + 1)->seconds, $this->job()->within(1)->seconds]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function noTimeLeft(): iterable
    {
        yield 'zero seconds' => [0];
        yield 'less than zero' => [-1];
    }

    #[DataProvider('noTimeLeft')]
    public function testAJobWithNoTimeLeftIsRefused(int $seconds): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->job()->within($seconds);
    }

    private function job(): JobReview
    {
        return new JobReview(new CommitId(str_repeat('a', 40)), 'correctness', self::createStub(JobReviewer::class));
    }
}
