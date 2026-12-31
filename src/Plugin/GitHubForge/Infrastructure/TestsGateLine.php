<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Plugin\Forge\Contract\CheckTestReport;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\GatesTestPass;
use Intakt\Plugin\Forge\Contract\SlowTestFile;
use SensitiveParameter;
use stdClass;

// Hands out only plain test paths, bounded seconds and an enum, because the change under test writes to the same log and the answer goes into a published issue (config/gates/src/GateResult.php writes the line).
final readonly class TestsGateLine
{
    private const string GATE = 'tests';
    private const string START = '{"gate":"'.self::GATE.'",';
    private const string SKIPPED = 'gates pass skipped, ';
    private const string LEFT = 'gates pass left to a run with ';
    private const int DEPTH = 4;
    // As many as the gate lists, so a forged line cannot flood the issue.
    private const int MOST_FILES = 10;
    // No dot but the one of `.php` and no other sign, so a name can neither climb out of the folder nor carry Markdown, a mention or an HTML comment.
    private const string TEST_FILE = '~^tests/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.php\z~';
    private const int LONGEST_NAME = 255;
    // A day, because no check job runs that long and a larger number can only be forged.
    private const int MOST_SECONDS = 86400;

    public function __construct(
        private LogStamps $stamps,
        private Redactor $redactor,
    ) {
    }

    // Read to its end, because a second line of this gate means that one of the two is not the gate's own.
    /**
     * @param iterable<string> $log
     *
     * @throws ForgeReadFailed
     */
    public function reportIn(#[SensitiveParameter] iterable $log): ?CheckTestReport
    {
        $found = null;
        foreach ($log as $raw) {
            [, $line] = $this->stamps->lineOf($raw);
            if (!str_starts_with($line, self::START)) {
                continue;
            }
            if (null !== $found) {
                throw new ForgeReadFailed('GitHub logged more than one line of the tests gate.');
            }
            $found = $line;
        }

        return null === $found ? null : $this->reportOf($found);
    }

    // Validated without exceptions from PHP's own functions and decoded to objects, because a trace or an associative decode would carry or reshape log text.
    /**
     * @throws ForgeReadFailed
     */
    private function reportOf(#[SensitiveParameter] string $line): CheckTestReport
    {
        $decoded = json_validate($line, self::DEPTH) ? json_decode($line, false, self::DEPTH) : null;
        if (!$decoded instanceof stdClass) {
            throw new ForgeReadFailed('GitHub logged a line of the tests gate that is not its JSON.');
        }

        $fields = get_object_vars($decoded) + ['gate' => null, 'slowest' => []];
        // Asked again after decoding, because a repeated `gate` field further on replaces the one the line starts with.
        if (self::GATE !== $fields['gate']) {
            throw new ForgeReadFailed('GitHub logged a line of the tests gate that names another gate too.');
        }

        $slowest = $fields['slowest'];
        if (!is_array($slowest) || count($slowest) > self::MOST_FILES) {
            throw new ForgeReadFailed(sprintf('GitHub logged a line of the tests gate without a list of at most %d slowest files.', self::MOST_FILES));
        }

        $files = array_map($this->fileOf(...), array_values($slowest));

        return new CheckTestReport($files, $this->gatesPassOf($fields, $files));
    }

    /**
     * @throws ForgeReadFailed
     */
    private function fileOf(#[SensitiveParameter] mixed $entry): SlowTestFile
    {
        $fields = $entry instanceof stdClass ? get_object_vars($entry) : [];
        $file = $fields['file'] ?? null;
        $seconds = $fields['seconds'] ?? null;

        return is_string($file) && $this->isPlainTestFile($file) && (is_float($seconds) || is_int($seconds)) && $seconds >= 0 && $seconds <= self::MOST_SECONDS
            ? new SlowTestFile($file, (float) $seconds)
            : throw new ForgeReadFailed('GitHub logged a slowest test file without a plain test path and its seconds.');
    }

    // Through the redactor too, because a credential can be spelled in the letters a path may hold.
    private function isPlainTestFile(#[SensitiveParameter] string $file): bool
    {
        return strlen($file) <= self::LONGEST_NAME && 1 === preg_match(self::TEST_FILE, $file) && $file === $this->redactor->redact($file);
    }

    // A missing note alone proves nothing, because a gate that stops before its tests writes neither a note nor files.
    /**
     * @param array<mixed>       $fields
     * @param list<SlowTestFile> $files
     */
    private function gatesPassOf(#[SensitiveParameter] array $fields, array $files): GatesTestPass
    {
        if (!array_key_exists('note', $fields)) {
            return [] === $files ? GatesTestPass::Unknown : GatesTestPass::Ran;
        }

        $note = is_string($fields['note']) ? $fields['note'] : '';

        return match (true) {
            str_starts_with($note, self::SKIPPED) => GatesTestPass::Skipped,
            str_starts_with($note, self::LEFT) => GatesTestPass::InAnotherJob,
            default => GatesTestPass::Unknown,
        };
    }
}
