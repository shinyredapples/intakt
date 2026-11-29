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
use WeakMap;

// The test environment's HTTP client: with a script directory it answers every call but those to the review server from the armed script after holding it for the script's weight and for as long as the journey holds the calls, so a consumer's model calls overlap measurably and reach no provider while its reviewers still read the change; without one it is the real client.
final readonly class ScriptedHttpClient implements HttpClientInterface, ResetInterface
{
    private MockHttpClient $scripted;

    /** @var WeakMap<ResponseInterface, true> */
    private WeakMap $madeByTheScript;

    /**
     * @param ?WeakMap<ResponseInterface, true> $madeByTheScript
     */
    public function __construct(
        private HttpClientInterface $inner,
        private ClockInterface $clock,
        private string $directory,
        private string $reviewServer,
        private KeptScript $kept = new KeptScript(),
        ?MockHttpClient $scripted = null,
        private ?string $baseUri = null,
        ?WeakMap $madeByTheScript = null,
    ) {
        $this->scripted = $scripted ?? new MockHttpClient($this->answer(...));
        /** @var WeakMap<ResponseInterface, true> $made */
        $made = $madeByTheScript ?? new WeakMap();
        $this->madeByTheScript = $made;
    }

    // By the address the request really goes to, its URL resolved against the base_uri, because a relative URL under a base_uri of the review server is a review-server call too.
    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $base = $options['base_uri'] ?? $this->baseUri;

        if ('' === $this->directory || $this->isTheReviewServer(RequestUrl::of($url, is_string($base) ? $base : null))) {
            return $this->inner->request($method, $url, $options);
        }

        $response = $this->scripted->request($method, $url, $options);
        $this->madeByTheScript[$response] = true;

        return $response;
    }

    #[Override]
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        // A list without the keys, because a generator read once to tell whose responses these are would reach the chosen client empty, and two responses it yields under one key would overwrite each other.
        $list = [];

        foreach ($responses instanceof ResponseInterface ? [$responses] : $responses as $response) {
            $list[] = $response;
        }

        if ('' === $this->directory) {
            return $this->inner->stream($list, $timeout);
        }

        // Each part through the client that made it, as request() recorded it, because a client's stream can read only its own responses.
        $scripted = array_values(array_filter($list, fn (ResponseInterface $response): bool => isset($this->madeByTheScript[$response])));
        $real = array_values(array_filter($list, fn (ResponseInterface $response): bool => !isset($this->madeByTheScript[$response])));

        return new ResponseStream($this->bothStreams($scripted, $real, $timeout));
    }

    // The scripted client takes the options too, so a scripted request is sent with the same defaults (a base_uri, headers) the real one would be; the record of scripted responses is shared, so any of the clients streams them right.
    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function withOptions(array $options): static
    {
        $base = $options['base_uri'] ?? $this->baseUri;

        return new self($this->inner->withOptions($options), $this->clock, $this->directory, $this->reviewServer, $this->kept, $this->scripted->withOptions($options), is_string($base) ? $base : null, $this->madeByTheScript);
    }

    // Passed on to the real client, since this decorator took over its kernel.reset tag; the kept script is left alone on purpose.
    #[Override]
    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
    }

    // By the address prefix, because the reviewer's MCP client calls under REVIEW_MCP_BASE_URL and a model call never goes there.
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
