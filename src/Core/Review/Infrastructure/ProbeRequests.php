<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Job\Contract\JobOutput;
use Intakt\Core\Job\Contract\JobOutputFile;
use Intakt\Core\Job\Contract\JobWatcher;
use Intakt\Core\Review\Contract\JobProbes;
use Intakt\Core\Review\Contract\ProbeFile;
use JsonException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

// The job's probe tool reaches the app only through the job's own output, which the runner already reads while the job runs, and gets its answer through a read-only folder of this job alone, so the job needs no network, socket or port for it. Every request is the job's text, so it is checked as untrusted; one look answers its requests one after the other, so two calls never spend the same budget.
// Built by ProbeFolder for one job and never a service, so what it keeps ends with the job.
#[Exclude]
final class ProbeRequests implements JobWatcher
{
    public const string REQUEST = '/\Aprobe-([1-9][0-9]{0,5})\.json\z/D';

    public const string ANSWER = 'answer-%d.json';

    // The same limit the job's tool keeps, so a request it would refuse is refused here too.
    public const int LONGEST_CONTENT_BYTES = 65536;

    private const string REFUSED = 'The probe request was refused: %s No probe ran, and there is no output.';

    // By request number, because a request handed to the probes once must never run or be charged again.
    /** @var array<int, true> */
    private array $handled = [];

    // By request number, kept until written, because an answer that could not be written must not cost a second run.
    /** @var array<int, string> */
    private array $undelivered = [];

    public function __construct(
        private readonly ReviewProbes $probes,
        private readonly JobProbes $review,
        // Mounted read-only into the job, so the job reads its answers there and cannot write one itself.
        private readonly string $answers,
        private readonly DateTimeImmutable $deadline,
        private readonly ClockInterface $clock,
        private readonly Filesystem $filesystem = new Filesystem(),
    ) {
    }

    // Never winds the job down, because the look only serves the probe tool and the job's time limit ends it. A request is handed to the probes once; an answer that could not be written is kept and written at a later look, so a failed write never runs or charges the probe again.
    public function shouldWindDown(JobOutput $soFar): bool
    {
        foreach ($this->requestsIn($soFar) as $number => $request) {
            if (!isset($this->handled[$number])) {
                $this->handled[$number] = true;
                $this->undelivered[$number] = $this->answerTo($request);
            }

            if (isset($this->undelivered[$number]) && $this->answered($number, $this->undelivered[$number])) {
                unset($this->undelivered[$number]);
            }
        }

        return false;
    }

    public function shouldWindDownSeeingNothing(): bool
    {
        return false;
    }

    public function signalled(): void
    {
    }

    // In the order the tool numbered them, so two calls of one look spend the budget in the order they were made.
    /**
     * @return array<int, string>
     */
    private function requestsIn(JobOutput $soFar): array
    {
        $requests = [];

        foreach ($soFar->files() as $file) {
            $number = $this->numberOf($file);

            if (null !== $number) {
                $requests[$number] = $file->contents;
            }
        }

        ksort($requests);

        return $requests;
    }

    private function numberOf(JobOutputFile $file): ?int
    {
        return 1 === preg_match(self::REQUEST, $file->name, $match) ? (int) $match[1] : null;
    }

    private function answerTo(string $request): string
    {
        try {
            $probe = $this->probeIn($request);
        } catch (JsonException $unreadable) {
            return sprintf(self::REFUSED, $unreadable->getMessage());
        }

        return $probe instanceof ProbeFile ? $this->probes->answer($this->review, $probe, $this->secondsLeft(...)) : sprintf(self::REFUSED, $probe);
    }

    // A refusal is text and not an exception, because the request is the job's untrusted text, where a bad one is expected.
    /**
     * @throws JsonException
     */
    private function probeIn(string $request): ProbeFile|string
    {
        $fields = json_decode($request, true, 2, JSON_THROW_ON_ERROR);

        return match (true) {
            !is_array($fields) || 2 !== count($fields) || !is_string($fields['name'] ?? null) || !is_string($fields['content'] ?? null) => 'it must be a JSON object of a name and a content, both text.',
            strlen($fields['content']) > self::LONGEST_CONTENT_BYTES => sprintf('the content is over %d bytes.', self::LONGEST_CONTENT_BYTES),
            !ProbeFile::accepts($fields['name']) => sprintf('"%s" is no probe name bin/probe accepts.', $fields['name']),
            default => new ProbeFile($fields['name'], $fields['content']),
        };
    }

    private function secondsLeft(): int
    {
        return (int) floor((float) $this->deadline->format('U.u') - (float) $this->clock->now()->format('U.u'));
    }

    // Renamed into place by dumpFile(), so the tool never reads half an answer.
    private function answered(int $number, string $text): bool
    {
        $answer = $this->answers.'/'.sprintf(self::ANSWER, $number);

        try {
            $this->filesystem->dumpFile($answer, json_encode(['text' => $text], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        } catch (IOException|JsonException) {
            // Kept for the next look, because a throw here would end the job's run and lose its answer; while no write succeeds, the tool waits until the job's time limit.
            return false;
        }

        return true;
    }
}
