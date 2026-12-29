<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\UseCase\RunBuildJob\BuildJobOutcome;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Plugin\Forge\Contract\ChangeText;

// The commits of a session its account's limit or a rejected login stopped, through the same hand-back check and signed push as a finished build's, because a commit nobody finished is as untrusted as any other.
final readonly class StoppedWork
{
    // Fixed words the forge never shows, because this push opens no pull request.
    private const string TITLE = 'chore: work of a build that stopped unfinished';

    public function __construct(
        private HandBackCheck $handBacks,
        private PushStep $pushes,
        private BuildCheckout $checkout,
    ) {
    }

    // With the head the branch then has, or with why the build cannot be continued; unchanged for a session without a commit.
    public function pushedOf(BuildTaskRequest $request, BuildJobOutcome $stopped): BuildJobOutcome
    {
        if (null === $stopped->bundle) {
            return $stopped;
        }

        $accepted = $this->handBacks->check($request, $stopped);

        if (!$accepted instanceof AcceptedHandBack) {
            return $stopped->withoutAConfirmedPush($this->reasonIn($accepted));
        }

        $attempted = new AttemptedHead($request->headClaim);
        $pushed = $this->pushes->outcomeOf($request->ofUnfinishedWork($attempted), new AcceptedChange($accepted, new ChangeText(self::TITLE, '')));

        return $pushed instanceof PushedBranch ? $this->takenIntoTheClone($request, $stopped, $pushed->head) : $stopped->withoutAConfirmedPush($this->reasonIn($pushed), $attempted->head);
    }

    private function reasonIn(EndedStep|string $failed): string
    {
        return $failed instanceof EndedStep ? (string) $failed->failure : $failed;
    }

    // The mirror first, because the signing gave the commits new ids and the next session's hand-back is checked against the branch the mirror holds.
    private function takenIntoTheClone(BuildTaskRequest $request, BuildJobOutcome $stopped, string $head): BuildJobOutcome
    {
        try {
            $this->checkout->refreshMirror($request->project, $request->remote);
            $this->checkout->takeCheckedHead($request->project, new BranchHead($request->branch, $head), $request->directory);
        } catch (BuildCheckoutFailed|ObjectIdMalformed $failure) {
            return $stopped->pushedAt($head)->notHandedOn($failure->getMessage());
        }

        return $stopped->pushedAt($head);
    }
}
