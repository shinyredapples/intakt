<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Contract;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AgentSession;
use Intakt\Core\Ai\Contract\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgentSession::class)]
#[UsesClass(Account::class)]
#[UsesClass(Provider::class)]
final class AgentSessionTest extends TestCase
{
    public function testAResumeOnTheAccountThatStoredItStaysAResume(): void
    {
        $session = AgentSession::resuming('session-1', 'codex.team', static function (): void {})->on(new Account(Provider::Codex, 'team'));

        self::assertSame(['session-1', 'codex.team'], [$session->resumedId, $session->account]);
    }

    public function testAResumeOnAnotherAccountOfTheSameProviderStartsANewSession(): void
    {
        $session = AgentSession::resuming('session-1', 'codex.team', static function (): void {})->on(new Account(Provider::Codex, Account::DEFAULT));

        self::assertSame([null, 'codex.default'], [$session->resumedId, $session->account]);
    }

    public function testAResumeOnAnotherProviderStartsANewSession(): void
    {
        $session = AgentSession::resuming('session-1', 'codex.default', static function (): void {})->on(new Account(Provider::ClaudeCode, Account::DEFAULT));

        self::assertFalse($session->resumes());
    }

    public function testTheContinuePromptAsksForTheFilesAgainBecauseOnlyAReadInTheResumedCallCounts(): void
    {
        self::assertStringContainsString('Read the files your answer relies on again through the review tools', AgentSession::CONTINUE);
    }
}
