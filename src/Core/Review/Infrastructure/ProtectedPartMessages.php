<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\PromptAssembly;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\ProtectedPart;
use Intakt\Core\Review\Contract\ReviewBrief;
use Intakt\Core\Review\Contract\ScopedReReview;
use Intakt\Core\Review\Contract\UntrustedSource;
use Symfony\AI\Platform\Message\UserMessage;

// Its own class, because what the class of the protected part is about is one concern apart from the diff the findings are about.
final readonly class ProtectedPartMessages
{
    public const string PATHS = 'The whole change touches these protected paths, given as a JSON list. The class you give in "protected" is of what the whole change does to them at the head under review.';

    public const string UNREADABLE = 'Intakt could not read which protected paths the whole change touches, so the whole change counts as its protected part: the class you give in "protected" is of the whole change at the head under review.';

    public const string PART_BESIDE_THE_DELTA = 'The protected part of the whole change, for the class you give in "protected" and for nothing else: a JSON list of the protected paths the whole change touches, then what the whole diff does to them, also where the delta leaves them alone. A listed path without a diff was changed by a commit of the change, but the whole diff no longer shows it. The delta stays the only diff you judge: report no finding on this part and cite no line of it.';

    public const string PART_BESIDE_THE_CUT_DIFF = 'The diff above was cut, so here is the protected part of the whole change, uncut, for the class you give in "protected" and for nothing else: a JSON list of the protected paths the whole change touches, then what the whole diff does to them. A listed path without a diff was changed by a commit of the change, but the whole diff no longer shows it. The diff above stays cut: what you were told about a cut text still holds.';

    public const string UNREADABLE_BESIDE_THE_DELTA = 'Intakt could not read which protected paths the whole change touches, so the whole diff follows as its protected part, for the class you give in "protected" and for nothing else. The delta stays the only diff you judge: report no finding on this part and cite no line of it.';

    public const string TOO_LONG = 'The protected part of the whole change is too long to show you here, so you cannot class all of it. Set "protected" to "loosens" when what you do see already weakens the rules those files enforce. Otherwise leave "protected" and "protected_reason" null, also although the change touches protected paths: the owner then decides.';

    public function __construct(
        private Fence $fence,
        private PromptAssembly $assembly,
        private PromptCut $cut,
    ) {
    }

    // Fenced, because file names and the diff are the author's text. Whole or not at all, because a class of a cut part would speak for what the reviewer never saw, while a class it leaves out sends the head to the owner. None for a change without protected paths.
    /**
     * @return list<UserMessage>
     */
    public function of(ReviewBrief $brief): array
    {
        $part = $brief->protected;
        if (!$part instanceof ProtectedPart) {
            return [];
        }

        $text = $part->untrustedText();
        if ($this->cut->cuts($text)) {
            return [$this->assembly->notice(self::TOO_LONG)];
        }

        $isUnreadable = null !== $part->changes->unreadable;
        if ($isUnreadable && null === $part->diff) {
            return [$this->assembly->notice(self::UNREADABLE)];
        }

        $intro = match (true) {
            $isUnreadable => self::UNREADABLE_BESIDE_THE_DELTA,
            null === $part->diff => self::PATHS,
            $brief->since instanceof ScopedReReview => self::PART_BESIDE_THE_DELTA,
            default => self::PART_BESIDE_THE_CUT_DIFF,
        };

        return [$this->assembly->user($intro, $this->fence->wrap(UntrustedSource::ProtectedPart, $text))];
    }
}
