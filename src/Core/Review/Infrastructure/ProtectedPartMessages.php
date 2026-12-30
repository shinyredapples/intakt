<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\UntrustedSource;
use Symfony\AI\Platform\Message\UserMessage;

// Its own class, because what the class of the protected part is about is one concern apart from the diff the findings are about.
final readonly class ProtectedPartMessages
{
    public const string PATHS = 'The whole change touches these protected paths, given as a JSON list. The class you give in "protected" is of what the whole change does to them at the head under review.';

    public const string UNREADABLE = 'Intakt could not read which protected paths the whole change touches, so the whole change counts as its protected part: the class you give in "protected" is of the whole change at the head under review.';

    public const string PART_BESIDE_THE_DELTA = 'The protected part of the whole change, for the class you give in "protected" and for nothing else: a JSON list of the protected paths the whole change touches, then what the whole diff does to them, also where the delta leaves them alone. A listed path without a diff was changed by a commit of the change, but the whole diff no longer shows it. The delta stays the only diff you judge: report no finding on this part and cite no line of it.';

    public const string UNREADABLE_BESIDE_THE_DELTA = 'Intakt could not read which protected paths the whole change touches, so the whole diff follows as its protected part, for the class you give in "protected" and for nothing else. The delta stays the only diff you judge: report no finding on this part and cite no line of it.';

    public function __construct(
        private Fence $fence,
        private PromptAssembly $assembly,
    ) {
    }

    // Fenced, because file names and the diff are the author's text; never cut, because a reviewer without file tools could not class what it is not shown. None for a change without protected paths.
    /**
     * @return list<UserMessage>
     */
    public function of(?ProtectedPart $part): array
    {
        if (!$part instanceof ProtectedPart) {
            return [];
        }

        if (null !== $part->changes->unreadable) {
            return [null === $part->diff ? $this->assembly->notice(self::UNREADABLE) : $this->assembly->user(self::UNREADABLE_BESIDE_THE_DELTA, $this->fence->wrap(UntrustedSource::ProtectedPart, $part->diff))];
        }

        // As JSON, because git allows a line break in a file name, which would read as another path; invalid bytes replaced, because a prompt takes only text.
        $paths = json_encode([...$part->changes->paths], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [null === $part->diff
            ? $this->assembly->user(self::PATHS, $this->fence->wrap(UntrustedSource::ProtectedPart, $paths))
            : $this->assembly->user(self::PART_BESIDE_THE_DELTA, $this->fence->wrap(UntrustedSource::ProtectedPart, $paths."\n\n".$part->diff))];
    }
}
