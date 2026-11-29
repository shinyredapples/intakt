<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Generator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

#[CoversClass(ScriptedHttpClient::class)]
#[UsesClass(ScriptDirectory::class)]
#[UsesClass(ScriptedCall::class)]
#[UsesClass(ScriptNotArmed::class)]
#[UsesClass(KeptScript::class)]
#[UsesClass(ProcParents::class)]
#[UsesClass(ProcessEntry::class)]
#[UsesClass(RequestUrl::class)]
final class ScriptedHttpClientTest extends TestCase
{
    private const string REVIEW_SERVER = 'http://localhost:7780';

    private string $path;

    public function testWithoutAScriptDirectoryEveryCallGoesToTheRealClient(): void
    {
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), '', self::REVIEW_SERVER);

        self::assertSame('real', $client->request('POST', 'https://localhost/v1/chat/completions')->getContent());
    }

    public function testACallIsAnsweredFromTheScriptAndHeldForItsWeight(): void
    {
        $clock = new MockClock('@1000');
        new ScriptDirectory($this->path, $clock)->arm(2.0, [['content_type' => 'application/json', 'body' => '{"answer":1}']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);

        $response = $client->request('POST', 'https://localhost/v1/chat/completions');

        self::assertSame('{"answer":1}', $response->getContent());
        self::assertSame(['application/json'], $response->getHeaders()['content-type']);
        self::assertEquals([new ScriptedCall(1, (int) getmypid(), (int) new ProcParents()->startOf((int) getmypid()), 1000.0, 1002.0)], new ScriptDirectory($this->path, $clock)->calls());
    }

    public function testAHeldCallEndsOnlyAfterItsWeightAndTheHold(): void
    {
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($this->path, $clock);
        $scripts->arm(2.0, [['content_type' => 'text/plain', 'body' => 'held']]);
        $scripts->hold();
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);

        $client->request('POST', 'https://localhost/v1/messages')->getContent();

        self::assertEqualsWithDelta(1062.0, $scripts->calls()[0]->endedAt, 0.1);
    }

    public function testTheScriptReadByTheFirstCallStaysForTheWholeProcess(): void
    {
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($this->path, $clock);
        $scripts->arm(1.0, [['content_type' => 'text/plain', 'body' => 'one'], ['content_type' => 'text/plain', 'body' => 'two']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);
        $first = $client->request('POST', 'https://localhost/a')->getContent();
        $scripts->arm(5.0, [['content_type' => 'text/plain', 'body' => 'armed again']]);

        $second = $client->request('POST', 'https://localhost/b')->getContent();

        self::assertSame(['one', 'two'], [$first, $second]);
        self::assertSame(1002, $clock->now()->getTimestamp());
    }

    public function testACallWithoutAnArmedScriptFails(): void
    {
        $client = new ScriptedHttpClient(new MockHttpClient(), new MockClock(), $this->path, self::REVIEW_SERVER);

        $this->expectException(ScriptNotArmed::class);

        $client->request('POST', 'https://localhost/v1/chat/completions')->getContent();
    }

    public function testAClientWithOtherOptionsKeepsAnsweringFromTheScript(): void
    {
        $clock = new MockClock('@1000');
        new ScriptDirectory($this->path, $clock)->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER)->withOptions(['timeout' => 5]);

        self::assertSame('scripted', $client->request('GET', 'https://localhost/')->getContent());
    }

    public function testAScriptedRequestKeepsTheBaseUriGivenThroughOtherOptions(): void
    {
        $clock = new MockClock('@1000');
        new ScriptDirectory($this->path, $clock)->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER)->withOptions(['base_uri' => 'https://localhost/']);

        self::assertSame('https://localhost/sample', $client->request('GET', '/sample')->getInfo('url'));
    }

    public function testAClientWithOtherOptionsKeepsTheScriptItsOriginReadBeforeTheScriptWasArmedAgain(): void
    {
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($this->path, $clock);
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'original']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);
        $client->request('GET', 'https://localhost/')->getContent();
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'armed again']]);

        self::assertSame('original', $client->withOptions(['timeout' => 5])->request('GET', 'https://localhost/')->getContent());
    }

    public function testTheOriginKeepsTheScriptAClientWithOtherOptionsReadFirst(): void
    {
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($this->path, $clock);
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'original']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);
        $client->withOptions(['timeout' => 5])->request('GET', 'https://localhost/')->getContent();
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'armed again']]);

        self::assertSame('original', $client->request('GET', 'https://localhost/')->getContent());
    }

    public function testAResetIsPassedOnToTheRealClient(): void
    {
        $real = new MockHttpClient(new MockResponse('real'));
        $client = new ScriptedHttpClient($real, new MockClock(), '', self::REVIEW_SERVER);
        $client->request('GET', 'https://localhost/')->getContent();

        $client->reset();

        self::assertSame(0, $real->getRequestsCount());
    }

    public function testAResetKeepsTheScriptReadFirst(): void
    {
        $clock = new MockClock('@1000');
        $scripts = new ScriptDirectory($this->path, $clock);
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'original']]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);
        $client->request('GET', 'https://localhost/')->getContent();
        $scripts->arm(0.0, [['content_type' => 'text/plain', 'body' => 'armed again']]);

        $client->reset();

        self::assertSame('original', $client->request('GET', 'https://localhost/')->getContent());
    }

    public function testWithAScriptDirectoryACallToTheReviewServerGoesToTheRealClient(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);

        self::assertSame('real', $client->request('POST', self::REVIEW_SERVER.'/mcp/review')->getContent());
        self::assertSame([], new ScriptDirectory($this->path, new MockClock())->calls());
    }

    public function testWithAScriptDirectoryACallToAnotherPortOfTheReviewServersHostIsScripted(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);

        self::assertSame('scripted', $client->request('POST', 'http://localhost:7781/mcp/review')->getContent());
    }

    public function testResponsesGivenAsAGeneratorAreAllStreamed(): void
    {
        $real = new MockHttpClient(new MockResponse('real'));
        $client = new ScriptedHttpClient($real, new MockClock(), $this->path, self::REVIEW_SERVER);
        $response = $client->request('POST', self::REVIEW_SERVER.'/mcp/review');
        $chunks = '';

        foreach ($client->stream((static fn () => yield $response)()) as $chunk) {
            $chunks .= $chunk->getContent();
        }

        self::assertSame('real', $chunks);
    }

    public function testAScriptedResponseIsStreamedLikeAnyOther(): void
    {
        $clock = new MockClock('@1000');
        new ScriptDirectory($this->path, $clock)->arm(0.0, [['content_type' => 'text/event-stream', 'body' => "data: one\n\n"]]);
        $client = new ScriptedHttpClient(new MockHttpClient(), $clock, $this->path, self::REVIEW_SERVER);
        $response = $client->request('GET', 'https://localhost/');
        $chunks = '';

        foreach ($client->stream($response) as $chunk) {
            $chunks .= $chunk->getContent();
        }

        self::assertSame("data: one\n\n", $chunks);
    }

    public function testAStreamOverScriptedAndReviewServerResponsesReadsEachPartThroughItsOwnClient(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $review = new MockHttpClient(new MockResponse('real'))->request('POST', self::REVIEW_SERVER.'/mcp/review');
        $real = $this->createMock(HttpClientInterface::class);
        $real->method('request')->willReturn($review);
        $real->expects($this->once())->method('stream')->with([$review], null)->willReturnCallback(static fn (): ResponseStreamInterface => new MockHttpClient()->stream($review));
        $client = new ScriptedHttpClient($real, new MockClock(), $this->path, self::REVIEW_SERVER);
        $responses = [$client->request('POST', 'https://localhost/v1/messages'), $client->request('POST', self::REVIEW_SERVER.'/mcp/review')];
        $chunks = [];

        foreach ($client->stream($responses) as $chunk) {
            $chunks[] = $chunk->getContent();
        }

        self::assertSame(['scripted', 'real'], array_values(array_filter($chunks, static fn (string $content): bool => '' !== $content)));
    }

    public function testTwoResponsesAGeneratorYieldsUnderOneKeyAreBothStreamed(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);
        $responses = (static function () use ($client): Generator {
            yield 'same' => $client->request('POST', 'https://localhost/v1/messages');
            yield 'same' => $client->request('POST', self::REVIEW_SERVER.'/mcp/review');
        })();
        $chunks = '';

        foreach ($client->stream($responses) as $chunk) {
            $chunks .= $chunk->getContent();
        }

        self::assertSame('scriptedreal', $chunks);
    }

    public function testARelativeUrlUnderABaseUriOfTheReviewServerGoesToTheRealClientAndIsStreamedThroughIt(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);
        $response = $client->withOptions(['base_uri' => self::REVIEW_SERVER])->request('POST', '/mcp/review');
        $chunks = '';

        foreach ($client->stream([$response]) as $chunk) {
            $chunks .= $chunk->getContent();
        }

        self::assertSame('real', $chunks);
        self::assertSame([], new ScriptDirectory($this->path, new MockClock())->calls());
    }

    public function testARelativeUrlWithABaseUriGivenWithTheRequestGoesToTheRealClient(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);

        self::assertSame('real', $client->request('POST', 'mcp/review', ['base_uri' => self::REVIEW_SERVER.'/'])->getContent());
    }

    public function testARelativeUrlUnderAnotherBaseUriIsScripted(): void
    {
        new ScriptDirectory($this->path, new MockClock())->arm(0.0, [['content_type' => 'text/plain', 'body' => 'scripted']]);
        $client = new ScriptedHttpClient(new MockHttpClient(new MockResponse('real')), new MockClock(), $this->path, self::REVIEW_SERVER);

        self::assertSame('scripted', $client->withOptions(['base_uri' => 'https://localhost/'])->request('POST', '/mcp/review')->getContent());
    }

    protected function setUp(): void
    {
        $this->path = new Filesystem()->tempnam(sys_get_temp_dir(), 'scripts-');
        new Filesystem()->remove($this->path);
        new Filesystem()->mkdir($this->path);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->path);
    }
}
