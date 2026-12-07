<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Generator;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;
use Symfony\Contracts\Service\ResetInterface;
use WeakMap;

// The test environment's HTTP client: with a script directory it answers every call from the armed script after holding it for the script's weight and for as long as the journey holds the directory, so a consumer's model calls overlap measurably and reach no provider; without one it is the real client.
final readonly class ScriptedHttpClient implements HttpClientInterface, ResetInterface
{
    // Longer than any wait of a journey, so a held call never ends on its own while the journey still waits for what the hold must show (a refused reviewer, a stop answer); a journey that fails releases it in its tearDown, and the ceiling only ends a call no one releases.
    private const float HOLD_CEILING_SECONDS = 100.0;

    private const float HOLD_POLL_SECONDS = 0.2;

    private MockHttpClient $scripted;

    public function __construct(
        private HttpClientInterface $inner,
        private ClockInterface $clock,
        private string $directory,
        private KeptScript $kept = new KeptScript(),
        ?MockHttpClient $scripted = null,
        /** @var WeakMap<object, mixed> */
        private WeakMap $scriptedResponses = new WeakMap(),
        // The review server's MCP URL, because a reviewer lists and calls its tools there through this client, and those requests must reach the server, not the script.
        private string $reviewServer = '',
    ) {
        $this->scripted = $scripted ?? new MockHttpClient($this->answer(...));
    }

    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ('' === $this->directory || ('' !== $this->reviewServer && $url === $this->reviewServer)) {
            return $this->inner->request($method, $url, $options);
        }

        $response = $this->scripted->request($method, $url, $options);
        $this->scriptedResponses[$response] = true;

        return $response;
    }

    #[Override]
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        if ('' === $this->directory) {
            return $this->inner->stream($responses, $timeout);
        }

        $scripted = [];
        $real = [];

        foreach ($responses instanceof ResponseInterface ? [$responses] : $responses as $response) {
            isset($this->scriptedResponses[$response]) ? $scripted[] = $response : $real[] = $response;
        }

        return match (true) {
            [] === $real => $this->scripted->stream($scripted, $timeout),
            [] === $scripted => $this->inner->stream($real, $timeout),
            default => new ResponseStream($this->bothStreamed($scripted, $real, $timeout)),
        };
    }

    // The scripted client takes the options too, so a scripted request is sent with the same defaults (a base_uri, headers) the real one would be.
    /**
     * @param array<mixed> $options
     */
    #[Override]
    public function withOptions(array $options): static
    {
        return new self($this->inner->withOptions($options), $this->clock, $this->directory, $this->kept, $this->scripted->withOptions($options), $this->scriptedResponses, $this->reviewServer);
    }

    // Passed on to the real client, since this decorator took over its kernel.reset tag; the kept script is left alone on purpose.
    #[Override]
    public function reset(): void
    {
        if ($this->inner instanceof ResetInterface) {
            $this->inner->reset();
        }
    }

    // The scripted answers come first, since they are ready, then the real client's; every chunk of both is yielded.
    /**
     * @param list<ResponseInterface> $scripted
     * @param list<ResponseInterface> $real
     */
    private function bothStreamed(array $scripted, array $real, ?float $timeout): Generator
    {
        foreach ([$this->scripted->stream($scripted, $timeout), $this->inner->stream($real, $timeout)] as $stream) {
            foreach ($stream as $response => $chunk) {
                yield $response => $chunk;
            }
        }
    }

    private function answer(): MockResponse
    {
        $scripts = new ScriptDirectory($this->directory, $this->clock);
        ['weight' => $weight, 'answers' => $answers] = $this->kept->readFrom($scripts);
        $call = $scripts->callStarted();
        $this->clock->sleep($weight);
        $this->waitWhileHeld($scripts);
        $scripts->callEnded($call);
        $answer = $answers[($call - 1) % count($answers)];

        $headers = ['content-type' => $answer['content_type'], ...(isset($answer['retry_after']) ? ['retry-after' => $answer['retry_after']] : [])];

        return new MockResponse($answer['body'], ['http_code' => $answer['status'] ?? 200, 'response_headers' => $headers]);
    }

    // Ended at the ceiling even when no one releases it, so a journey that fails before its release still sees every call end within a step's 120 seconds.
    private function waitWhileHeld(ScriptDirectory $scripts): void
    {
        $until = $this->seconds() + self::HOLD_CEILING_SECONDS;

        while ($scripts->isHeld() && $this->seconds() < $until) {
            $this->clock->sleep(self::HOLD_POLL_SECONDS);
        }
    }

    private function seconds(): float
    {
        return (float) $this->clock->now()->format('U.u');
    }
}
