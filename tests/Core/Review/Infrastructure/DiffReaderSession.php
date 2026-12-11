<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Infrastructure\CodexDiffParts;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// Talks to the job's diff reader as Codex does, over its standard input and output, and logs each tool call as Codex's exec --json does, so a test sees what the real reader answers.
final readonly class DiffReaderSession
{
    public const string READER = __DIR__.'/../../../../docker/job/read-review-diff.mjs';

    private const string ID = 'id';

    /**
     * @param list<string> $command
     */
    public function __construct(
        private array $command,
    ) {
    }

    public static function on(string $file): self
    {
        return new self([self::node(), self::READER, $file]);
    }

    // Skipped where node is missing, because the reader runs on the node every review image holds for its CLIs.
    public static function node(): string
    {
        return new ExecutableFinder()->find('node') ?? TestCase::markTestSkipped('This machine has no node.');
    }

    // Ids by place, because the reader may answer in any order and the handshake Codex makes first takes id 0.
    /**
     * @param list<array<string, mixed>> $requests
     *
     * @return list<array<mixed>>
     */
    public function answersTo(array $requests): array
    {
        $lines = [
            ['jsonrpc' => '2.0', self::ID => 0, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'],
        ];
        foreach ($requests as $place => $request) {
            $lines[] = ['jsonrpc' => '2.0', self::ID => $place + 1, ...$request];
        }
        $run = new Process($this->command, null, null, implode("\n", array_map(static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR), $lines))."\n", 20);
        $run->mustRun();
        $answers = [];
        foreach (array_filter(explode("\n", $run->getOutput()), static fn (string $line): bool => '' !== $line) as $line) {
            $answer = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            assert(is_array($answer) && is_int($answer[self::ID] ?? null));
            $answers[$answer[self::ID]] = $answer;
        }
        ksort($answers);

        return array_values(array_slice($answers, 1, null, true));
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    public function call(string $tool, array $arguments): array
    {
        return $this->answersTo([$this->callOf($tool, $arguments)])[0];
    }

    public function partCount(): int
    {
        $label = self::textsOf($this->call(CodexDiffParts::TOOL, ['part' => 1]))[0] ?? '';
        preg_match('/ of (\d+)\.$/', $label, $count);

        return (int) ($count[1] ?? 0);
    }

    /**
     * @return list<mixed>
     */
    public function toolNames(): array
    {
        return array_column($this->tools(), 'name');
    }

    /**
     * @return list<int|string>
     */
    public function argumentNames(): array
    {
        $schema = $this->tools()[0]['inputSchema'] ?? null;
        $properties = is_array($schema) ? $schema['properties'] ?? null : null;

        return is_array($properties) ? array_keys($properties) : [];
    }

    /**
     * @param array<mixed> $answer
     *
     * @return array<mixed>
     */
    public static function resultOf(array $answer): array
    {
        return is_array($answer['result'] ?? null) ? $answer['result'] : [];
    }

    /**
     * @param array<mixed> $answer
     *
     * @return list<string>
     */
    public static function textsOf(array $answer): array
    {
        $content = self::resultOf($answer)['content'] ?? null;

        return is_array($content) ? array_values(array_map(static fn (mixed $block): string => is_array($block) && is_string($block['text'] ?? null) ? $block['text'] : '', $content)) : [];
    }

    /**
     * @param array<mixed> $answer
     */
    public static function isError(array $answer): bool
    {
        return true === (self::resultOf($answer)['isError'] ?? false);
    }

    // As Codex's exec --json logs a call of the reader's tool: the reader's answer as it came, completed unless the reader marked it an error.
    /**
     * @param list<int> $parts
     *
     * @return list<array<string, mixed>>
     */
    public function codexEventsReading(array $parts): array
    {
        $answers = $this->answersTo(array_map(fn (int $part): array => $this->callOf(CodexDiffParts::TOOL, ['part' => $part]), $parts));
        $events = [];
        foreach ($answers as $place => $answer) {
            $result = self::resultOf($answer);
            $events[] = ['type' => 'item.completed', 'item' => [
                'id' => 'item_'.$place,
                'type' => 'mcp_tool_call',
                'server' => CodexDiffParts::SERVER,
                'tool' => CodexDiffParts::TOOL,
                'arguments' => ['part' => $parts[$place]],
                'result' => ['content' => $result['content'] ?? [], 'structured_content' => null],
                'error' => null,
                'status' => self::isError($answer) ? 'failed' : 'completed',
            ]];
        }

        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function codexEventsReadingEveryPart(): array
    {
        return $this->codexEventsReading(range(1, $this->partCount()));
    }

    /**
     * @return list<array<mixed>>
     */
    private function tools(): array
    {
        $tools = self::resultOf($this->answersTo([['method' => 'tools/list']])[0])['tools'] ?? null;

        return is_array($tools) ? array_values(array_filter($tools, is_array(...))) : [];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function callOf(string $tool, array $arguments): array
    {
        return ['method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]];
    }
}
