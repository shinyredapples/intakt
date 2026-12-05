<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(CiRunOrigin::class)]
#[UsesClass(ChangeId::class)]
final class CiRunOriginTest extends TestCase
{
    #[TestWith(['pull_request'])]
    #[TestWith(['pull_request_target'])]
    #[TestWith(['pull_request_review'])]
    public function testARunOfAPullRequestEventThatNamesNoneIsOfAnUnnamedPullRequest(string $event): void
    {
        self::assertTrue(new CiRunOrigin('ci', $event, null)->isOfAnUnnamedPullRequest());
    }

    #[TestWith(['push'])]
    #[TestWith(['check_suite'])]
    #[TestWith(['schedule'])]
    #[TestWith(['merge_group'])]
    public function testARunOfAnotherEventThatNamesNoPullRequestIsARunOnTheHeadItself(string $event): void
    {
        self::assertFalse(new CiRunOrigin('ci', $event, null)->isOfAnUnnamedPullRequest());
    }

    public function testAPullRequestRunThatNamesItsPullRequestIsNotUnnamed(): void
    {
        self::assertFalse(new CiRunOrigin('ci', 'pull_request', new ChangeId('https://github.com/acme/widgets/pull/7'))->isOfAnUnnamedPullRequest());
    }
}
