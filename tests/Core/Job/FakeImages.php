<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Symfony\Component\HttpClient\Response\MockResponse;

// Kept apart from FakeDockerEngine, because an update is played through the images the engine holds: it has every image unless a test names the ones it has.
final class FakeImages
{
    private const string IMAGE_ID = 'sha256:2d2f1c0b5f6e4a3b9c8d7e6f5a4b3c2d1e0f9a8b7c6d5e4f3a2b1c0d9e8f7a6b';

    /** @var list<string>|null */
    private ?array $held = null;

    /** @var list<array{image: string, context: string}> */
    private array $builds = [];

    /** @var list<string> */
    private array $failingLines = [];

    private string $refusal = '';

    public function holdOnly(string ...$images): void
    {
        $this->held = array_values($images);
    }

    public function holds(string $image): bool
    {
        return null === $this->held || in_array($image, $this->held, true);
    }

    // The engine answers a failed step as an error line after a 200, behind the output up to that step.
    public function failBuildsWith(string $error, string ...$output): void
    {
        $this->failingLines = [...array_map(static fn (string $line): string => json_encode(['stream' => $line."\n"], JSON_THROW_ON_ERROR), array_values($output)), json_encode(['error' => $error], JSON_THROW_ON_ERROR)];
    }

    public function refuseBuildsWith(string $message): void
    {
        $this->refusal = $message;
    }

    public function buildAgain(): void
    {
        $this->failingLines = [];
        $this->refusal = '';
    }

    /**
     * @return list<string>
     */
    public function asked(): array
    {
        return array_column($this->builds, 'image');
    }

    // The tar the engine was sent for its last build.
    public function lastContext(): string
    {
        return array_last($this->builds)['context'] ?? '';
    }

    /**
     * @param array<string, mixed>     $options
     * @param array<int|string, mixed> $query
     */
    // Null lets the fake engine answer, for an image it holds and for every call that is not about images.
    public function answer(string $path, array $options, array $query): ?MockResponse
    {
        if ('build' === $path) {
            return $this->build(is_string($query['t'] ?? null) ? $query['t'] : '', $options['body'] ?? null);
        }

        if (1 !== preg_match('#^images/(.+)/json$#', $path, $call) || $this->holds(rawurldecode($call[1]))) {
            return null;
        }

        return $this->refused(404, 'No such image: '.rawurldecode($call[1]));
    }

    private function build(string $image, mixed $body): MockResponse
    {
        $this->builds[] = ['image' => $image, 'context' => $this->sent($body)];

        if ('' !== $this->refusal) {
            return $this->refused(500, $this->refusal);
        }

        if ([] !== $this->failingLines) {
            return new MockResponse(implode("\n", $this->failingLines)."\n");
        }

        $this->held = null === $this->held ? null : [...$this->held, $image];

        return new MockResponse(json_encode(['aux' => ['ID' => self::IMAGE_ID]], JSON_THROW_ON_ERROR)."\n");
    }

    private function sent(mixed $body): string
    {
        $sent = '';

        while ($body instanceof Closure && is_string($chunk = $body(16_372)) && '' !== $chunk) {
            $sent .= $chunk;
        }

        return $sent;
    }

    private function refused(int $status, string $message): MockResponse
    {
        return new MockResponse(json_encode(['message' => $message], JSON_THROW_ON_ERROR), ['http_code' => $status]);
    }
}
