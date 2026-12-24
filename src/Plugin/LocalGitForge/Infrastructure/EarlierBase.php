<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use Closure;
use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What a base held at an earlier moment, which only a whole history can tell.
#[Exclude]
final readonly class EarlierBase
{
    /**
     * @param Closure(list<string>): string $read runs one git command in the clone
     */
    public function __construct(private Closure $read)
    {
    }

    // First parents only, because a commit of a merged branch can be older than the merge that brought it into the base. Empty when the base had no commit yet, because a head then lacks nothing.
    /**
     * @return list<string>
     */
    public function newestAt(DateTimeImmutable $at, string $tip): array
    {
        preg_match_all('/^[0-9a-f]+$/m', ($this->read)(['rev-list', '--first-parent', '--max-count=1', '--min-age='.$at->getTimestamp(), $tip, '--']), $newest);

        return $newest[0];
    }

    // Because git lists a shallow boundary as parentless, so the walk to an earlier moment can end there without an error. Asked after the reads, so a cut made during them shows too.
    /**
     * @throws ForgeReadFailed
     */
    public function refuseShallowHistory(): void
    {
        if ('false' !== trim(($this->read)(['rev-parse', '--is-shallow-repository']))) {
            throw new ForgeReadFailed('the repository\'s history is shallow, so what the base held at an earlier moment cannot be told.');
        }
    }
}
