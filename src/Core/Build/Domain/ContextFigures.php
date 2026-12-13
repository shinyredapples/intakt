<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Domain;

// Only recorded for people to read and malformed outside the script's exact form, because the builder can write the stream build.sh takes context.log from (docs/architecture/build-context.md).
final readonly class ContextFigures
{
    // Far above the largest text the script writes (about 400 bytes), so the form is never matched on a text the builder made large.
    public const int MAX_BYTES = 1024;

    private const int LARGEST = 5;

    private const string NUMBER = '(?:0|[1-9][0-9]{0,14})';

    private const string FORM = '/\Afirst_turn (?<turn>-|'.self::NUMBER.')\nresults (?<results>'.self::NUMBER.') (?<bytes>'.self::NUMBER.')\n(?<largest>(?:largest '.self::NUMBER.' [A-Za-z]+ [a-z\/-]+\n){0,'.self::LARGEST.'})\z/';

    /**
     * @param list<array{tool: ToolLabel, shape: ?CommandShape, bytes: int}> $largest
     */
    private function __construct(
        public ContextReading $reading,
        public ?int $firstTurnTokens = null,
        public int $toolResults = 0,
        public int $toolResultBytes = 0,
        public array $largest = [],
    ) {
    }

    public static function fromHandedBack(string $text): self
    {
        if (strlen($text) > self::MAX_BYTES || 1 !== preg_match(self::FORM, $text, $match)) {
            return new self(ContextReading::Malformed);
        }

        $results = (int) $match['results'];
        $bytes = (int) $match['bytes'];
        $largest = self::largestIn($match['largest']);

        if (null === $largest || !self::fitsTheTotals($largest, $results, $bytes)) {
            return new self(ContextReading::Malformed);
        }

        return new self(ContextReading::Read, '-' === $match['turn'] ? null : (int) $match['turn'], $results, $bytes, $largest);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        if (ContextReading::Read !== $this->reading) {
            return ['reading' => $this->reading->value];
        }

        return [
            'reading' => $this->reading->value,
            'first_turn_tokens' => $this->firstTurnTokens,
            'tool_results' => $this->toolResults,
            'tool_result_bytes' => $this->toolResultBytes,
            'largest' => array_map(static fn (array $result): array => ['tool' => $result['tool']->value, 'shape' => $result['shape']?->value, 'bytes' => $result['bytes']], $this->largest),
        ];
    }

    /**
     * @return list<array{tool: ToolLabel, shape: ?CommandShape, bytes: int}>|null
     */
    private static function largestIn(string $lines): ?array
    {
        $largest = [];

        foreach (explode("\n", rtrim($lines, "\n")) as $line) {
            if ('' === $line) {
                continue;
            }
            [, $bytes, $tool, $shape] = explode(' ', $line);
            $result = self::labelled((int) $bytes, ToolLabel::tryFrom($tool), $shape);

            if (null === $result) {
                return null;
            }
            $largest[] = $result;
        }

        return $largest;
    }

    // A shape on Bash lines only, because the script writes one for Bash calls and for no other tool.
    /**
     * @return array{tool: ToolLabel, shape: ?CommandShape, bytes: int}|null
     */
    private static function labelled(int $bytes, ?ToolLabel $tool, string $shape): ?array
    {
        $command = '-' === $shape ? null : CommandShape::tryFrom($shape);

        if (!$tool instanceof ToolLabel || ('-' !== $shape && !$command instanceof CommandShape) || (ToolLabel::Bash === $tool) !== $command instanceof CommandShape) {
            return null;
        }

        return ['tool' => $tool, 'shape' => $command, 'bytes' => $bytes];
    }

    // The script lists the largest results, largest first, one for each result up to the limit, so any other list was not written by it.
    /**
     * @param list<array{tool: ToolLabel, shape: ?CommandShape, bytes: int}> $largest
     */
    private static function fitsTheTotals(array $largest, int $results, int $bytes): bool
    {
        $sizes = array_column($largest, 'bytes');
        $sorted = $sizes;
        rsort($sorted);

        if ($sizes !== $sorted || count($largest) !== min($results, self::LARGEST)) {
            return false;
        }

        $omitted = $bytes - array_sum($sizes);
        $omittedResults = $results - count($largest);

        // Because the script lists the largest first, so each result it left out is at most the smallest one listed.
        return $omitted >= 0 && $omitted <= $omittedResults * (array_last($sizes) ?? 0);
    }
}
