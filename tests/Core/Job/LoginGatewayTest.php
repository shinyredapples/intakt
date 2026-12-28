<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\VendorLimit;
use Intakt\Core\Job\Infrastructure\EgressLog;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

// Speaks HTTP over a plain socket, because a client library would not send most of what a hostile command can.
#[CoversNothing]
final class LoginGatewayTest extends TestCase
{
    private const string GATEWAY = __DIR__.'/../../../docker/egress-proxy/login-gateway.mjs';
    private const string LOGIN = 'dummy login of the account';
    private const string PASS = 'pass-of-this-job';
    private const string SIGNED_IN = 'Authorization: Bearer '.self::PASS;
    private const array REJECTED = [':status' => '401'];
    private const array LIMITED = ['anthropic-ratelimit-unified-reset' => '4102444800'];

    private string $folder;

    private LocalEgressProxy $proxy;

    #[TestWith(['Accept: */*'], 'no pass')]
    #[TestWith(['Authorization: Bearer another-pass'], 'another pass')]
    #[TestWith([self::SIGNED_IN.'x'], 'the pass and more')]
    #[TestWith(['Authorization: '.self::PASS], 'the pass without its scheme')]
    #[TestWith(['X-Api-Key: '.self::PASS], 'the pass as a key')]
    public function testARequestWithoutThePassOfTheJobIsRefusedAndNeverReachesTheVendor(string $header): void
    {
        $answer = $this->answerTo('POST /v1/messages', $header);

        $this->assertRefused(401, 'the request does not carry the pass of this job', $answer);
    }

    #[TestWith(['/v1/messages'], 'a message')]
    #[TestWith(['/v1/messages?beta=true'], 'a message as the CLI asks for it')]
    #[TestWith(['/v1/messages/count_tokens'], 'a token count')]
    #[TestWith(['/v1/messages/count_tokens?beta=true'], 'a token count as the CLI asks for it')]
    public function testAnOperationTheCliNeedsReachesTheVendorSignedIn(string $target): void
    {
        $answer = $this->answerTo('POST '.$target, self::SIGNED_IN);

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $answer);
        self::assertSame(
            [['POST', $target, 'Bearer '.self::LOGIN]],
            array_map(static fn (array $request): array => [$request['method'], $request['path'], $request['headers']['authorization'] ?? null], $this->vendorRequests()),
        );
    }

    #[TestWith(['GET /v1/messages'], 'a read of messages')]
    #[TestWith(['DELETE /v1/messages'], 'a deletion')]
    #[TestWith(['OPTIONS /v1/messages/count_tokens'], 'another method on the token count')]
    #[TestWith(['TRACE /v1/messages'], 'an echo of the request')]
    #[TestWith(['GET /v1/models'], 'the list of models')]
    #[TestWith(['POST /v1/files'], 'an upload')]
    #[TestWith(['POST /v1/messages/batches'], 'a batch, which outlives the job')]
    #[TestWith(['GET /api/oauth/profile'], 'the profile of the account')]
    #[TestWith(['POST /v1/oauth/token'], 'a new login')]
    #[TestWith(['POST /'], 'no operation')]
    #[TestWith(['POST /v1/messages/'], 'a slash more')]
    #[TestWith(['POST //v1/messages'], 'a slash more in front')]
    #[TestWith(['POST /V1/Messages'], 'another letter case')]
    #[TestWith(['POST /v1/%6dessages'], 'an encoded letter')]
    #[TestWith(['POST /v1/messages%3Fbeta=true'], 'an encoded question mark')]
    #[TestWith(['POST /v1/messages/../files'], 'a way out of an allowed path')]
    #[TestWith(['POST /v1/files?/v1/messages'], 'an allowed path in the query')]
    #[TestWith(['POST /v1/messages#files'], 'a fragment')]
    #[TestWith(['POST //other.example/v1/messages'], 'another host in the path')]
    #[TestWith(['POST http://other.example/v1/messages'], 'an address of another host')]
    #[TestWith(['OPTIONS *'], 'no path')]
    #[TestWith(['POST /backend-api/codex/responses'], 'the request of the other vendor\'s CLI')]
    public function testAnyOtherOperationIsRefusedAlsoWithThePassAndNeverReachesTheVendor(string $request): void
    {
        $answer = $this->answerTo($request, self::SIGNED_IN);

        $this->assertRefused(403, 'the gateway does not forward this operation', $answer);
    }

    public function testACodexRequestIsSignedInAsTheAccountOfTheLoginWhateverTheJobNames(): void
    {
        $this->startTheGatewayForCodex();

        $answer = $this->answerTo('POST /backend-api/codex/responses', self::SIGNED_IN, 'ChatGPT-Account-ID: another-account', 'Cookie: session=1', 'OpenAI-Organization: other', 'OpenAI-Project: other');

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $answer);
        [$request] = $this->vendorRequests();
        self::assertSame(['Bearer '.self::LOGIN, 'dummy-account'], [$request['headers']['authorization'] ?? null, $request['headers']['chatgpt-account-id'] ?? null]);
        self::assertSame([], array_intersect(['cookie', 'openai-organization', 'openai-project'], array_keys($request['headers'])));
    }

    #[TestWith(['GET /backend-api/codex/responses'], 'a read')]
    #[TestWith(['GET /backend-api/codex/models'], 'the list of models')]
    #[TestWith(['POST /backend-api/codex/responses/compact'], 'a compaction')]
    #[TestWith(['GET /backend-api/wham/usage'], 'the usage of the account')]
    #[TestWith(['POST /v1/messages'], 'the request of the other vendor\'s CLI')]
    public function testACodexGatewayForwardsNoOtherOperation(string $request): void
    {
        $this->startTheGatewayForCodex();

        $answer = $this->answerTo($request, self::SIGNED_IN);

        $this->assertRefused(403, 'the gateway does not forward this operation', $answer);
    }

    public function testTheVendorGetsTheLoginInPlaceOfWhatTheJobSentAndOnlyOnItsOwnHost(): void
    {
        $answer = $this->answerTo('POST /v1/messages', self::SIGNED_IN, 'X-Api-Key: key-of-the-job', 'Proxy-Authorization: Basic abc', 'Anthropic-Beta: some-beta');

        self::assertStringContainsString('{"answered":true}', $answer);
        [$request] = $this->vendorRequests();
        self::assertSame(['Bearer '.self::LOGIN, 'some-beta'], [$request['headers']['authorization'] ?? null, $request['headers']['anthropic-beta'] ?? null]);
        self::assertStringStartsWith('127.0.0.1:', $request['headers']['host'] ?? '');
        self::assertSame([], array_intersect(['x-api-key', 'proxy-authorization'], array_keys($request['headers'])));
    }

    // Unframed, the body would be read as a second request, which the gateway never judged.
    public function testABodyWithoutALengthReachesTheVendorAsTheBodyOfItsOneRequest(): void
    {
        $body = "GET /v1/models HTTP/1.1\r\nHost: x\r\n\r\n";

        $this->answerTo('POST /v1/messages', self::SIGNED_IN, 'Transfer-Encoding: chunked', '', sprintf("%x\r\n%s\r\n0", strlen($body), $body));

        self::assertSame([['/v1/messages', $body]], array_map(static fn (array $request): array => [$request['path'], $request['body']], $this->vendorRequests()));
    }

    public function testAnAnswerArrivesWhileTheVendorStillWritesItAndARequestGivenUpEndsAtTheVendor(): void
    {
        $connection = $this->sent('POST /v1/messages?held', self::SIGNED_IN);

        self::assertStringContainsString('first part', $this->readUntil('first part', $connection));
        self::assertSame([], $this->proxy->requests());

        fclose($connection);

        self::assertSame(['{"gone":"/v1/messages?held"}'], $this->awaitedRequests());
    }

    // Without the last chunk, so the CLI sees a broken answer and never takes a part of one for the whole.
    public function testAnAnswerTheVendorBreaksOffReachesTheJobAsBrokenOff(): void
    {
        $answer = $this->answerTo('POST /v1/messages?broken', self::SIGNED_IN);

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $answer);
        self::assertStringEndsNotWith("0\r\n\r\n", $answer);
    }

    public function testAVendorThatCannotBeReachedIsReportedAndTheGatewayKeepsServing(): void
    {
        $this->proxy->stopVendor();

        foreach (['first', 'second'] as $request) {
            $answer = $this->answerTo('POST /v1/messages?'.$request, self::SIGNED_IN);

            self::assertStringStartsWith("HTTP/1.1 502 Bad Gateway\r\n", $answer, $request);
            self::assertStringContainsString('the vendor cannot be reached', $answer);
            self::assertStringNotContainsString(self::LOGIN, $answer);
        }
    }

    /**
     * @param array<string, string> $headers
     */
    #[TestWith([['retry-after' => '3600'], 3600], 'by its delay')]
    #[TestWith([['anthropic-ratelimit-unified-reset' => '4102444800'], null], 'by the reset of the plan')]
    public function testManyLimitedAnswersWriteOneLineWithTheEndOfTheLimitAndNothingOfTheLogin(array $headers, ?int $delay): void
    {
        $this->limitTheAccount($headers);
        $before = (int) filemtime($this->folder.LocalEgressProxy::LIMITS);

        foreach (range(1, 3) as $ignored) {
            self::assertStringStartsWith("HTTP/1.1 429 Too Many Requests\r\n", $this->answerTo('POST /v1/messages?beta=true', self::SIGNED_IN));
        }

        $limit = new EgressLog()->limitIn($this->proxy->standardOutput());
        self::assertSame(1, substr_count($this->proxy->output(), 'the vendor limits the account'));
        self::assertInstanceOf(VendorLimit::class, $limit);
        $end = (int) $limit->resetsAt?->getTimestamp();
        null === $delay ? self::assertSame(4102444800, $end) : self::assertContains($end - $before - $delay, range(0, 20));
        self::assertStringNotContainsString(self::LOGIN, $this->proxy->output());
    }

    /**
     * @param array<string, string> $first
     */
    #[TestWith([['retry-after' => '5']], 'after a short limit')]
    #[TestWith([[]], 'after a limit without an end')]
    public function testAClearlyLaterEndOfAStandingLimitIsWrittenToo(array $first): void
    {
        foreach ([$first, ['anthropic-ratelimit-unified-reset' => '4102444800'], ['anthropic-ratelimit-unified-reset' => '4102444860'], []] as $headers) {
            $this->limitTheAccount($headers);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        }

        self::assertSame(4102444800, new EgressLog()->limitIn($this->proxy->standardOutput())?->resetsAt?->getTimestamp());
        self::assertSame(2, substr_count($this->proxy->output(), 'the vendor limits the account'));
    }

    public function testEndsThatMoveOverAndOverCannotFloodTheLog(): void
    {
        foreach (range(1, 25) as $day) {
            $this->limitTheAccount(['anthropic-ratelimit-unified-reset' => (string) (4102444800 + 86400 * $day)]);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        }

        self::assertSame(20, substr_count($this->proxy->output(), 'the vendor limits the account'));
    }

    /**
     * @param array<string, string> $headers
     */
    #[TestWith([[]], 'none')]
    #[TestWith([['retry-after' => 'Wed, 21 Oct 2026 07:28:00 GMT']], 'a date')]
    #[TestWith([['retry-after' => '-5']], 'a negative delay')]
    #[TestWith([['retry-after' => '99999999999999']], 'a delay past any limit')]
    public function testALimitWithoutAUsableEndIsWrittenWithoutOne(array $headers): void
    {
        $this->limitTheAccount($headers);

        $this->answerTo('POST /v1/messages', self::SIGNED_IN);

        self::assertEquals(new VendorLimit(null), new EgressLog()->limitIn($this->proxy->standardOutput()));
    }

    public function testAnAccountTheVendorAnswersAgainIsNoLongerLimited(): void
    {
        $this->limitTheAccount(['retry-after' => '1']);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);

        // A token count first, because only an answered message shows that the account may spend again.
        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $this->answerTo('POST /v1/messages/count_tokens', self::SIGNED_IN));
        self::assertInstanceOf(VendorLimit::class, new EgressLog()->limitIn($this->proxy->standardOutput()));

        $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        self::assertNull(new EgressLog()->limitIn($this->proxy->standardOutput()));
    }

    public function testALimitOnTokenCountsIsNotTheAccounts(): void
    {
        $this->limitTheAccount([]);

        self::assertStringStartsWith("HTTP/1.1 429 Too Many Requests\r\n", $this->answerTo('POST /v1/messages/count_tokens', self::SIGNED_IN));

        self::assertNull(new EgressLog()->limitIn($this->proxy->standardOutput()));
    }

    public function testAJobThatIsLimitedOverAndOverCannotFloodTheLog(): void
    {
        foreach (range(1, 25) as $ignored) {
            $this->limitTheAccount([]);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
            new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        }

        self::assertSame([20, 20], [substr_count($this->proxy->output(), 'limits the account'), substr_count($this->proxy->output(), 'answers the account again')]);
    }

    public function testRepeatedVendorRejectionsWriteOneLineAndNothingOfTheLogin(): void
    {
        $this->limitTheAccount(self::REJECTED);

        foreach (range(1, 3) as $ignored) {
            self::assertStringStartsWith("HTTP/1.1 401 Unauthorized\r\n", $this->answerTo('POST /v1/messages?beta=true', self::SIGNED_IN));
        }

        self::assertSame(1, substr_count($this->proxy->standardOutput(), "login gateway: the vendor rejects the login of the account\n"));
        self::assertStringNotContainsString(self::LOGIN, $this->proxy->output());
    }

    // The 401 of the gateway itself, which any command of the job can cause, must not take a working account out.
    public function testAWrongPassAndARejectedTokenCountAreNoVendorRejection(): void
    {
        $this->limitTheAccount(self::REJECTED);

        self::assertStringStartsWith("HTTP/1.1 401 Unauthorized\r\n", $this->answerTo('POST /v1/messages', 'Authorization: Bearer another-pass'));
        self::assertStringStartsWith("HTTP/1.1 401 Unauthorized\r\n", $this->answerTo('POST /v1/messages/count_tokens', self::SIGNED_IN));

        self::assertSame('', $this->proxy->standardOutput());

        $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        self::assertTrue(new EgressLog()->rejectsTheLoginIn($this->proxy->standardOutput()));
    }

    public function testAVendorRejectionEndsOnceTheVendorAnswersTheAccountAgain(): void
    {
        $this->limitTheAccount(self::REJECTED);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);

        self::assertSame("login gateway: the vendor rejects the login of the account\nlogin gateway: the vendor answers the account again\n", $this->proxy->standardOutput());
        self::assertFalse(new EgressLog()->rejectsTheLoginIn($this->proxy->standardOutput()));
    }

    // A limit after a rejection too, because the vendor limits only an account whose login it took.
    public function testTheLastOfALimitAndAVendorRejectionStands(): void
    {
        $limited = ['anthropic-ratelimit-unified-reset' => '4102444800'];
        $stands = [];

        foreach ([$limited, self::REJECTED, $limited] as $refusal) {
            $this->limitTheAccount($refusal);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
            $log = $this->proxy->standardOutput();
            $stands[] = [new EgressLog()->limitIn($log)?->resetsAt?->getTimestamp(), new EgressLog()->rejectsTheLoginIn($log)];
        }

        self::assertSame([[4102444800, false], [null, true], [4102444800, false]], $stands);
    }

    public function testAJobWithVendorRejectionsOverAndOverCannotFloodTheLog(): void
    {
        foreach (range(1, 25) as $ignored) {
            $this->limitTheAccount(self::REJECTED);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
            new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        }

        self::assertSame([20, 20], [substr_count($this->proxy->output(), 'rejects the login'), substr_count($this->proxy->output(), 'answers the account again')]);
    }

    /**
     * @param array<string, string> $last
     * @param array<string, string> $next
     * @param array{bool, bool}     $lastStands
     */
    #[TestWith([self::REJECTED, ['anthropic-ratelimit-unified-reset' => '4200000000'], [false, true]], 'a rejection, then a limit')]
    #[TestWith([['anthropic-ratelimit-unified-reset' => '4200000000'], self::REJECTED, [true, false]], 'a limit, then a rejection')]
    public function testTheLastNoticeEndsOnceTheVendorAnswersOtherwise(array $last, array $next, array $lastStands): void
    {
        foreach (range(1, 19) as $day) {
            $this->limitTheAccount(['anthropic-ratelimit-unified-reset' => (string) (4102444800 + 86400 * $day)]);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        }
        $stands = [];

        foreach ([$last, $next, $last, $next] as $refusal) {
            $this->limitTheAccount($refusal);
            $this->answerTo('POST /v1/messages', self::SIGNED_IN);
            $log = $this->proxy->standardOutput();
            $stands[] = [new EgressLog()->limitIn($log) instanceof VendorLimit, new EgressLog()->rejectsTheLoginIn($log)];
        }

        self::assertSame([$lastStands, [false, false], [false, false], [false, false]], $stands);
        self::assertSame(21, substr_count($this->proxy->standardOutput(), "\n"));
    }

    /**
     * @param array<string, string> $refusal
     * @param array{bool, bool}     $stands
     */
    #[TestWith([self::LIMITED, [true, false]], 'a limit')]
    #[TestWith([self::REJECTED, [false, true]], 'a rejected login')]
    public function testARefusalStandsUntilAMessageSentAfterItIsAnswered(array $refusal, array $stands): void
    {
        $older = $this->sentToBeAnsweredLast();
        $this->limitTheAccount($refusal);
        self::assertStringNotContainsString(' 200 OK', $this->answerTo('POST /v1/messages', self::SIGNED_IN));

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $this->releasedAnswer($older));
        self::assertSame($stands, $this->standing());
        self::assertSame(1, substr_count($this->proxy->standardOutput(), "\n"));

        new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);
        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $this->answerTo('POST /v1/messages', self::SIGNED_IN));
        self::assertSame([false, false], $this->standing());
        self::assertSame(1, substr_count($this->proxy->standardOutput(), 'answers the account again'));
    }

    // Although the repeat writes no line of its own, because the vendor refused again after it took the older request.
    /**
     * @param array<string, string> $refusal
     * @param array{bool, bool}     $stands
     */
    #[TestWith([self::LIMITED, [true, false]], 'a limit')]
    #[TestWith([self::REJECTED, [false, true]], 'a rejected login')]
    public function testAMessageSentBeforeARepeatedRefusalDoesNotEndIt(array $refusal, array $stands): void
    {
        $this->limitTheAccount($refusal);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);
        new Filesystem()->remove($this->folder.LocalEgressProxy::LIMITS);
        $older = $this->sentToBeAnsweredLast();
        $this->limitTheAccount($refusal);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);

        self::assertStringStartsWith("HTTP/1.1 200 OK\r\n", $this->releasedAnswer($older));
        self::assertSame($stands, $this->standing());
    }

    /**
     * @param array<string, string> $older
     * @param array<string, string> $refusal
     * @param array{bool, bool}     $stands
     */
    #[TestWith([self::REJECTED, self::LIMITED, [true, false]], 'a rejection, then a limit')]
    #[TestWith([self::LIMITED, self::REJECTED, [false, true]], 'a limit, then a rejection')]
    public function testAnOlderRefusalThatArrivesLastDoesNotReplaceTheStandingOne(array $older, array $refusal, array $stands): void
    {
        $this->limitTheAccount($older);
        $connection = $this->sentToBeAnsweredLast();
        $this->limitTheAccount($refusal);
        $this->answerTo('POST /v1/messages', self::SIGNED_IN);

        self::assertStringStartsWith(sprintf('HTTP/1.1 %s ', $older[':status'] ?? '429'), $this->releasedAnswer($connection));
        self::assertSame($stands, $this->standing());
    }

    #[TestWith([self::PASS."\n"], 'no login')]
    #[TestWith(["\n".self::LOGIN."\n"], 'no pass')]
    #[TestWith([self::PASS."\n".self::LOGIN."\x01\n"], 'a login no header can hold')]
    public function testAGatewayWithoutAUsablePassAndLoginDoesNotStart(string $input): void
    {
        $gateway = new Process(
            ['node', self::GATEWAY, '0', 'http://127.0.0.1:9'],
            input: $input,
            timeout: 20,
        );

        self::assertSame(1, $gateway->run());
        self::assertSame("login gateway: no usable pass and login were given\n", $gateway->getOutput().$gateway->getErrorOutput());
    }

    protected function setUp(): void
    {
        if (!LocalEgressProxy::canRun()) {
            self::markTestSkipped('The login gateway needs node.');
        }

        $this->folder = sys_get_temp_dir().'/intakt-login-gateway-'.bin2hex(random_bytes(6));
        $this->proxy = $this->startProxy([]);
    }

    protected function tearDown(): void
    {
        $this->proxy->stop();
        new Filesystem()->remove([$this->folder, $this->folder.LocalEgressProxy::LIMITS]);
    }

    private function startTheGatewayForCodex(): void
    {
        $this->proxy->stop();
        new Filesystem()->remove($this->folder);
        $this->proxy = $this->startProxy(['INTAKT_EGRESS_LOGIN_ACCOUNT' => 'dummy-account']);
    }

    /**
     * @param array<string, string> $more
     */
    private function startProxy(array $more): LocalEgressProxy
    {
        return LocalEgressProxy::start($this->folder, [
            'INTAKT_EGRESS_SQUID_CONF' => 'http_access deny all',
            'INTAKT_EGRESS_LOGIN_PORT' => '3129',
            'INTAKT_EGRESS_LOGIN_UPSTREAM' => 'https://api.vendor.example',
            'INTAKT_EGRESS_LOGIN_PASS' => self::PASS,
            'INTAKT_EGRESS_LOGIN_TOKEN' => self::LOGIN,
            ...$more,
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function limitTheAccount(array $headers): void
    {
        new Filesystem()->dumpFile($this->folder.LocalEgressProxy::LIMITS, json_encode(['Bearer '.self::LOGIN => $headers], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT));
    }

    private function answerTo(string $request, string ...$lines): string
    {
        $connection = $this->sent($request, 'Connection: close', ...$lines);
        $answer = (string) stream_get_contents($connection);
        self::assertFalse(stream_get_meta_data($connection)['timed_out'], 'the gateway left the connection open');
        fclose($connection);

        return $answer;
    }

    /**
     * @return resource
     */
    private function sent(string $request, string ...$lines)
    {
        $connection = stream_socket_client(str_replace('http://', 'tcp://', $this->proxy->address()), timeout: 20);

        if (false === $connection) {
            throw new RuntimeException('The gateway takes no connection.');
        }

        stream_set_timeout($connection, 20);
        fwrite($connection, implode("\r\n", [$request.' HTTP/1.1', 'Host: other.example', ...$lines, '', '']));

        return $connection;
    }

    // Returns once the vendor has the request, so every request a test sends next is the newer one.
    /**
     * @return resource
     */
    private function sentToBeAnsweredLast()
    {
        $before = count($this->proxy->requests());
        $connection = $this->sent('POST /v1/messages?older', 'Connection: close', self::SIGNED_IN);
        self::assertCount($before + 1, $this->awaitedRequests($before + 1));

        return $connection;
    }

    // Released by a token count, because its own answer says nothing about the account.
    /**
     * @param resource $connection
     */
    private function releasedAnswer($connection): string
    {
        $this->answerTo('POST /v1/messages/count_tokens?release', self::SIGNED_IN);
        $answer = (string) stream_get_contents($connection);
        fclose($connection);

        return $answer;
    }

    /**
     * @return array{bool, bool}
     */
    private function standing(): array
    {
        $log = $this->proxy->standardOutput();

        return [new EgressLog()->limitIn($log) instanceof VendorLimit, new EgressLog()->rejectsTheLoginIn($log)];
    }

    private function assertRefused(int $status, string $message, string $answer): void
    {
        self::assertStringStartsWith(sprintf('HTTP/1.1 %d ', $status), $answer);
        self::assertStringContainsString($message, $answer);
        self::assertSame([], $this->proxy->requests());
        self::assertStringNotContainsString(self::LOGIN, $answer.$this->proxy->output());
    }

    /**
     * @return non-empty-list<array{method: string, path: string, headers: array<string, string>, body: string}>
     */
    private function vendorRequests(): array
    {
        /** @var non-empty-list<array{method: string, path: string, headers: array<string, string>, body: string}> $requests */
        $requests = array_map(static fn (string $line): mixed => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $this->proxy->requests());

        return $requests;
    }

    /**
     * @param resource $connection
     */
    private function readUntil(string $part, $connection): string
    {
        $read = '';

        while (!str_contains($read, $part) && !feof($connection) && !stream_get_meta_data($connection)['timed_out']) {
            $read .= fread($connection, 8192);
        }

        return $read;
    }

    /**
     * @return list<string>
     */
    private function awaitedRequests(int $number = 1): array
    {
        $deadline = hrtime(true) + 20_000_000_000;

        while (count($this->proxy->requests()) < $number && hrtime(true) < $deadline) {
            usleep(10_000);
        }

        return $this->proxy->requests();
    }
}
