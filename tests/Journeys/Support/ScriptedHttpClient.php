<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Generator;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\ChunkInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;

// The test environment's HTTP client: with a script directory it answers every call but those to the review server from the armed script after holding it for the script's weight and for as long as the journey holds the calls, so a consumer's model calls overlap measurably and reach no provider while its reviewers still read the change; without one it is the real client.
final readonly class ScriptedHttpClient implements HttpClientInterface, ResetInterface
{
    private MockHttpClient $scripted;

    public function __construct(
        private HttpClientInterface $inner,
        private ClockInterface $clock,
        private string $directory,
        private string $reviewServer,
        private KeptScript $kept = new KeptScript(),
        ?MockHttpClient $scripted = null,
    ) {
        $this->scripted = $scripted ?? new MockHttpClient($this->answer(...));
    }

    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ('' === $this->directory || $this->isTheReviewServer($url)) {
            return $this->inner->request($method, $url, $options);
        }

        return $this->scripted->request($method, $url, $options);
    }

    #[Override]
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        // A list, because a generator read once to tell whose responses these are would reach the chosen client empty.
        $responses = $responses instanceof ResponseInterface ? [$responses] : [...$responses];

        if ('' === $this->directory) {
            return $this->inner->stream($responses, $timeout);
        }

        // Each part through the client that made it, by the same address rule request() routes by, because a client's stream can read only its own responses.
        $real = array_values(array_filter($responses, fn (ResponseInterface $response): bool => is_string($url = $response->getInfo('url')) && $this->isTheReviewServer($url)));
        $scripted = array_values(array_filter($responses, fn (ResponseInterface $response): bool => !in_array($response, $real, true)));

        return new ResponseStream($this->bothStreams($scripted, $real, $timeout));
    }

    // The scripted client takes the options too, so a scripted request is sent with the same defaults (a base_uri, headers) the real one would be.
    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->clock, $this->directory, $this->reviewServer, $this->kept, $this->scripted->withOptions($options));
    }

    // Passed on to the real client, since this decorator took over its kernel.reset tag; the kept script is left alone on purpose.
    #[Override]
    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
    }

    // By the address prefix, because the reviewer's MCP client sends absolute URLs under REVIEW_MCP_BASE_URL and a model call never goes there.
    private function isTheReviewServer(string $url): bool
    {
        return '' !== $this->reviewServer && str_starts_with($url, rtrim($this->reviewServer, '/').'/');
    }

    /**
     * @param list<ResponseInterface> $scripted
     * @param list<ResponseInterface> $real
     *
     * @return Generator<ResponseInterface, ChunkInterface>
     */
    private function bothStreams(array $scripted, array $real, ?float $timeout): Generator
    {
        yield from $this->scripted->stream($scripted, $timeout);
        yield from $this->inner->stream($real, $timeout);
    }

    private function answer(): MockResponse
    {
        $scripts = new ScriptDirectory($this->directory, $this->clock);
        ['weight' => $weight, 'answers' => $answers] = $this->kept->readFrom($scripts);
        $call = $scripts->callStarted();
        $this->clock->sleep($weight);
        $scripts->waitWhileHeld();
        $scripts->callEnded($call);
        $answer = $answers[($call - 1) % count($answers)];

        return new MockResponse($answer['body'], ['response_headers' => ['content-type' => $answer['content_type']]]);
    }
}
