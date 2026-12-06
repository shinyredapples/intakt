<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCiStartNudges;
use Intakt\Plugin\GitHubForge\Infrastructure\PartIssueCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\PullRequestAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GitHubCiStartNudges::class)]
#[UsesClass(PartIssueCalls::class)]
#[UsesClass(PullRequestAddress::class)]
#[UsesClass(ChangeId::class)]
final class GitHubCiStartNudgesTest extends TestCase
{
    private const string PULL_REQUEST = 'https://github.com/acme/widget/pull/7';

    public function testNudgingClosesThePullRequestAndOpensItAgain(): void
    {
        $tracker = new ScriptedIssueTracker();

        new GitHubCiStartNudges($tracker->calls())->nudge(new ChangeId(self::PULL_REQUEST));

        $patches = array_values(array_filter($tracker->requests, static fn (string $request): bool => str_starts_with($request, 'PATCH ') || str_starts_with($request, 'POST ')));
        self::assertSame(['https://api.github.com/repos/acme/widget/pulls/7', 'https://api.github.com/repos/acme/widget/pulls/7'], array_map(static fn (string $request): string => substr($request, strpos($request, ' ') + 1), $patches));
        self::assertStringStartsWith('PATCH ', $patches[0]);
    }

    public function testARefusedNudgeFailsAsAForgeWrite(): void
    {
        $tracker = new ScriptedIssueTracker();
        $tracker->refusal = 422;

        $this->expectException(ForgeWriteFailed::class);

        new GitHubCiStartNudges($tracker->calls())->nudge(new ChangeId(self::PULL_REQUEST));
    }
}
