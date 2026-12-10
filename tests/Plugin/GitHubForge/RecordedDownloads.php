<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Generator;
use Symfony\Component\HttpClient\DecoratorTrait;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

// Counts the chunks a reader takes from the stream, because a mock response holds its whole body before the first chunk is handed out.
final class RecordedDownloads implements HttpClientInterface
{
    use DecoratorTrait;

    /** @var list<ResponseInterface> */
    public array $responses = [];

    public int $chunksTaken = 0;

    /**
     * @param array<mixed> $options
     */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $response = $this->client->request($method, $url, $options);
        $this->responses[] = $response;

        return $response;
    }

    /**
     * @param ResponseInterface|iterable<array-key, ResponseInterface> $responses
     */
    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        return new ResponseStream($this->counted($this->client->stream($responses, $timeout)));
    }

    private function counted(ResponseStreamInterface $stream): Generator
    {
        foreach ($stream as $response => $chunk) {
            ++$this->chunksTaken;
            yield $response => $chunk;
        }
    }
}
