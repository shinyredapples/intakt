<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Review\Contract\ReviewJobFailed;
use Intakt\Core\Review\Infrastructure\ReviewJobFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewJobFailed::class)]
#[CoversClass(ReviewJobFailure::class)]
final class ReviewJobFailedTest extends TestCase
{
    public function testAReviewJobFailureCarriesWordsThatNeverContainTheCliReason(): void
    {
        $failed = ReviewJobFailure::refused('sk-secret-key leaked')->asFailed();

        self::assertStringContainsString('sk-secret-key', $failed->getMessage());
        self::assertStringNotContainsString('sk-secret-key', $failed->keySafeInWords());
    }

    public function testAnExitedCliIsNamedWithItsStatusInTheWords(): void
    {
        $failed = ReviewJobFailure::cliFailed(Provider::ClaudeCode, 3, [])->asFailed();

        self::assertSame('the reviewer\'s CLI claude_code exited with 3', $failed->keySafeInWords());
    }
}
