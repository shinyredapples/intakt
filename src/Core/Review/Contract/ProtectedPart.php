<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Git\Contract\ProtectedChanges;

// What the whole change does to protected paths at the head under review, because a reviewer's class is of that part and never of a delta: docs/design/05-architecture/08-merge.md
final readonly class ProtectedPart
{
    public function __construct(
        public ProtectedChanges $changes,
        // Null for a reviewer shown the whole diff uncut, because that holds the part already; one shown a delta or a cut diff needs it beside that.
        public ?string $diff = null,
    ) {
    }

    // One home for the note and for what counts beside it, because a class of a part the reviewer was told it cannot see must never pass as one of the whole part.
    public function isTooLongToShow(PromptCut $cut): bool
    {
        return $cut->cuts($this->untrustedText());
    }

    // The whole text a reviewer is given, because its paths are the author's too and can alone be longer than a prompt text may be. Empty when the paths could not be read and the reviewer is shown the whole diff.
    public function untrustedText(): string
    {
        if (null !== $this->changes->unreadable) {
            return (string) $this->diff;
        }

        // As JSON, because git allows a line break in a file name, which would read as another path; invalid bytes replaced, because a prompt takes only text.
        $paths = json_encode([...$this->changes->paths], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return null === $this->diff ? $paths : $paths."\n\n".$this->diff;
    }
}
