<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use NoDiscard;

final readonly class JobOutput
{
    /** @var list<JobOutputFile> */
    private array $files;

    // The name of the optional file that did not fit, because a caller must be able to tell a file left out from one the job never wrote.
    public ?string $leftOut;

    public function __construct(JobOutputFile ...$files)
    {
        $byName = [];
        foreach ($files as $file) {
            $byName[$file->name] = $file;
        }

        $this->files = array_values($byName);
        $this->leftOut = null;
    }

    #[NoDiscard('the output itself is not changed')]
    public function leavingOut(string $name): self
    {
        return clone($this, ['leftOut' => $name]);
    }

    /**
     * @return list<JobOutputFile>
     */
    public function files(): array
    {
        return $this->files;
    }

    public function contents(string $name): ?string
    {
        return array_find($this->files, static fn (JobOutputFile $file): bool => $name === $file->name)?->contents;
    }
}
