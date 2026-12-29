<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Review\Contract\ReviewJobRequest;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewJobRequest::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountLogin::class)]
#[UsesClass(HeldLogin::class)]
#[UsesClass(ResolvedModel::class)]
final class ReviewJobRequestTest extends TestCase
{
    private const string CODEX_LOGIN = '{"OPENAI_API_KEY":"PLANT-api-key","tokens":{"id_token":"PLANT-id","access_token":"PLANT-access","refresh_token":"PLANT-refresh","account_id":"acc-1"},"last_refresh":"2026-12-01T00:00:00Z"}';

    /**
     * @return iterable<string, array{string}>
     */
    public static function codexSecrets(): iterable
    {
        yield 'the id token' => ['PLANT-id'];
        yield 'the access token' => ['PLANT-access'];
        yield 'the refresh token' => ['PLANT-refresh'];
        yield 'an API key' => ['PLANT-api-key'];
        yield 'the whole login' => [self::CODEX_LOGIN];
    }

    #[DataProvider('codexSecrets')]
    public function testEachSecretOfACodexLoginIsRedactedOnItsOwn(string $secret): void
    {
        self::assertSame('Bearer [redacted] failed', $this->codexRequest(self::CODEX_LOGIN)->withoutLogin('Bearer '.$secret.' failed'));
    }

    public function testATokenOfACodexLoginIsRedactedWhenJsonEscapesIt(): void
    {
        self::assertSame('{"t":"[redacted]"}', $this->codexRequest(self::CODEX_LOGIN)->withoutLogin('{"t":"PLANT-access"}'));
    }

    public function testATokenWithACharacterThatJsonEscapesIsRedactedInItsEscapedForm(): void
    {
        $login = '{"tokens":{"access_token":"PLANT/access"}}';

        self::assertSame('{"t":"[redacted]"}', $this->codexRequest($login)->withoutLogin('{"t":"PLANT\/access"}'));
    }

    public function testACodexLoginWithAnEmptyAccountIdStillRedactsItsTokens(): void
    {
        $login = '{"tokens":{"access_token":"PLANT-access","account_id":""}}';

        self::assertSame('Bearer [redacted] failed', $this->codexRequest($login)->withoutLogin('Bearer PLANT-access failed'));
    }

    public function testThePartsOfACodexLoginThatAreNoSecretStayInTheText(): void
    {
        self::assertSame('refreshed 2026-12-01T00:00:00Z', $this->codexRequest(self::CODEX_LOGIN)->withoutLogin('refreshed 2026-12-01T00:00:00Z'));
    }

    public function testACodexLoginThatIsNoJsonIsRedactedAsAWhole(): void
    {
        self::assertSame('it is [redacted]', $this->codexRequest('PLANT-plain-login')->withoutLogin('it is PLANT-plain-login'));
    }

    public function testATextWithoutAnySecretHidesTheLoginAnotherHeldValueAndASecretShapeButKeepsTheRest(): void
    {
        $text = 'api PLANT-access via PLANT-pass at https://user:PLANT-word@registry.example, Bearer PLANT-access-and-more ended';

        self::assertSame('api [redacted] via [redacted] at https://[redacted]@registry.example, [redacted] ended', $this->codexRequest(self::CODEX_LOGIN)->withoutAnySecret($text, 'PLANT-pass'));
    }

    public function testATextOfARunWithoutALoginStillLosesTheOtherHeldValueAndASecretShape(): void
    {
        $request = new ReviewJobRequest('demo', 'checkout', str_repeat('a', 40), 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'prompt');

        self::assertSame('PLANT-access via [redacted] and [redacted]', $request->withoutAnySecret('PLANT-access via PLANT-pass and Bearer PLANT-other', 'PLANT-pass'));
    }

    public function testAClaudeCodeLoginIsRedactedAsAWholeAndNotReadAsCodexJson(): void
    {
        $login = '{"tokens":{"access_token":"kept-part"}}';
        $request = new ReviewJobRequest('demo', 'checkout', str_repeat('a', 40), 'correctness', new ResolvedModel(Provider::ClaudeCode, 'claude-sonnet-5-5'), 'prompt', new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), $login));

        self::assertSame('kept-part and [redacted]', $request->withoutLogin('kept-part and '.$login));
    }

    public function testARunWithARefreshedLoginRedactsItsNewTokens(): void
    {
        $refreshed = $this->codexRequest(self::CODEX_LOGIN)->withLogin(new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), str_replace('PLANT-access', 'PLANT-fresh', self::CODEX_LOGIN)));

        self::assertSame('[redacted]', $refreshed->withoutLogin('PLANT-fresh'));
        self::assertSame(['correctness', 'prompt'], [$refreshed->reviewer, $refreshed->prompt]);
    }

    public function testARunRefusesARefreshedLoginOfAnotherProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->codexRequest(self::CODEX_LOGIN)->withLogin(new AccountLogin(new Account(Provider::ClaudeCode, Account::DEFAULT), 'token'));
    }

    #[DataProvider('codexSecrets')]
    public function testEachSecretOfACodexLoginIsHeldForTheJobsRunner(string $secret): void
    {
        self::assertSame('http://x/[redacted]', $this->codexRequest(self::CODEX_LOGIN)->heldLogin()?->redactedIn('http://x/'.$secret));
    }

    public function testARunWithoutALoginHoldsNoneForTheJobsRunner(): void
    {
        self::assertNull(new ReviewJobRequest('demo', 'checkout', str_repeat('a', 40), 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'prompt')->heldLogin());
    }

    private function codexRequest(string $login): ReviewJobRequest
    {
        return new ReviewJobRequest('demo', 'checkout', str_repeat('a', 40), 'correctness', new ResolvedModel(Provider::Codex, 'gpt-5.5'), 'prompt', new AccountLogin(new Account(Provider::Codex, Account::DEFAULT), $login));
    }
}
