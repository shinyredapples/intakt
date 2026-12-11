<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Symfony\Component\HttpClient\Response\MockResponse;

// The network calls of the fake engine, kept apart so a test can see which networks exist and the engine's refusals stay as strict as the real ones.
final class FakeNetworks
{
    /** @var array<string, array<string, mixed>> */
    private array $networks = [];

    /** @var array<string, string> */
    private array $ids = [];

    /** @var array<string, string> */
    private array $made = [];

    private int $next = 0;

    /**
     * @param Closure(): array<string, FakeContainer> $containers
     */
    public function __construct(private readonly Closure $containers)
    {
    }

    // An empty install leaves the install label out, so a test plays a network made before the label existed.
    public function leave(string $job, string $install): void
    {
        $this->add(['Name' => 'intakt-job-'.$job, 'Internal' => true, 'Labels' => ['intakt.job' => $job, ...('' === $install ? [] : ['intakt.install' => $install])]]);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->networks);
    }

    /**
     * @return array<string, mixed>
     */
    public function of(string $name): array
    {
        return $this->networks[$name];
    }

    // Kept after the network is removed, so a test can still tell which network a job was attached to.
    public function idOf(string $name): string
    {
        return $this->made[$name];
    }

    // Resolved, because the engine takes either an id or a name wherever a network is named.
    public function nameOf(string $idOrName): string
    {
        $name = array_search($idOrName, $this->ids, true);

        return is_string($name) ? $name : $idOrName;
    }

    /**
     * @param list<string> $names
     *
     * @return list<string>
     */
    public function missing(array $names): array
    {
        return array_values(array_diff($names, ['none', 'bridge'], $this->names()));
    }

    // Null for a call that is not about networks, so the engine answers it instead.
    /**
     * @param array<string, mixed> $options
     */
    public function answer(string $method, string $path, array $options): ?MockResponse
    {
        return match (true) {
            'POST' === $method && 'networks/create' === $path => $this->create($options),
            'GET' === $method && 'networks' === $path => $this->json($this->listing()),
            'DELETE' === $method && 1 === preg_match('#^networks/([\w.-]+)$#', $path, $call) => $this->remove($call[1]),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $options
     */
    private function create(array $options): MockResponse
    {
        /** @var array{Name: string, Internal: bool, Labels: array<string, string>} $network */
        $network = json_decode(is_string($options['body'] ?? null) ? $options['body'] : '{}', true, flags: JSON_THROW_ON_ERROR);

        if (isset($this->networks[$network['Name']])) {
            return $this->json(['message' => sprintf('network with name %s already exists', $network['Name'])], 409);
        }

        return $this->json(['Id' => $this->add($network)], 201);
    }

    /**
     * @param array<string, mixed> $network
     */
    private function add(array $network): string
    {
        $name = is_string($network['Name'] ?? null) ? $network['Name'] : '';
        $this->networks[$name] = $network;
        $this->ids[$name] = sprintf('feed%06d', ++$this->next);
        $this->made[$name] = $this->ids[$name];

        return $this->ids[$name];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listing(): array
    {
        return array_map(fn (string $name): array => ['Id' => $this->ids[$name], ...$this->networks[$name]], $this->names());
    }

    /**
     * @param array<mixed> $body
     */
    private function json(array $body, int $status = 200): MockResponse
    {
        return new MockResponse(json_encode($body, JSON_THROW_ON_ERROR), ['http_code' => $status, 'response_headers' => ['content-type' => 'application/json']]);
    }

    // By id or name, as the engine takes either; refused while a container is still on it, because the real engine refuses that too.
    private function remove(string $idOrName): MockResponse
    {
        $name = $this->nameOf($idOrName);

        if (!isset($this->networks[$name])) {
            return $this->json(['message' => sprintf('network %s not found', $idOrName)], 404);
        }

        if ([] !== array_filter(($this->containers)(), static fn (FakeContainer $container): bool => in_array($name, $container->networks, true))) {
            return $this->json(['message' => sprintf('error while removing network: network %s has active endpoints', $name)], 403);
        }

        unset($this->networks[$name], $this->ids[$name]);

        return new MockResponse('', ['http_code' => 204]);
    }
}
