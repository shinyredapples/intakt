<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Build\Contract\BuildStep;
use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Git\Contract\BranchHead;
use Intakt\Core\Git\Contract\BuildCheckout;
use Intakt\Core\Git\Contract\BuildCheckoutFailed;
use Intakt\Core\Git\Contract\ObjectIdMalformed;
use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use Intakt\Core\HandBack\Contract\AcceptedHandBack;
use Intakt\Core\HandBack\Contract\HandBack;
use Intakt\Core\HandBack\Contract\HandBackBranchRefused;
use Intakt\Core\HandBack\Contract\HandBackChecks;
use Intakt\Core\HandBack\Contract\HandBackNotChecked;
use Intakt\Core\HandBack\Contract\HandBackRefusal;
use Intakt\Core\HandBack\Contract\RefusedHandBack;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

// An accepted head moves the clone's branch, because the job committed in a clone of its own.
final readonly class HandBackCheck
{
    public function __construct(
        private BuildCheckout $checkout,
        private HandBackChecks $checks,
        private HandBackFile $files,
        private BuildChangeSize $sizes,
    ) {
    }

    // The accepted hand-back for the push, otherwise the refusal's fixed text or the failure's message, never anything of the bundle, because what the build handed back is untrusted.
    public function check(BuildTaskRequest $request, string $bundle, ?BuildRemainder $remainder = null): AcceptedHandBack|EndedStep|string
    {
        return $this->files->check($request, $bundle, fn (HandBack $handBack): AcceptedHandBack|EndedStep|string => $this->acceptedOf($request, $handBack, $remainder));
    }

    private function acceptedOf(BuildTaskRequest $request, HandBack $handBack, ?BuildRemainder $remainder): AcceptedHandBack|EndedStep|string
    {
        try {
            $result = $this->resultOf($handBack, $remainder);

            if ($result instanceof RefusedHandBack) {
                return EndedStep::ofFailedChecks(BuildStep::HandBackCheck, $result->reason());
            }

            // A rework pushes only on its accepted head, because the push leases on this base and a deleted branch's base would recreate it.
            $accepted = $request->acceptedHead();

            if (null !== $accepted && $result->base !== $accepted) {
                return sprintf('the branch %s is not on the sent-back head the rework was accepted for, so nothing is pushed', $request->branch);
            }

            $head = new BranchHead($request->branch, $result->head);
            // Before the clone takes the head, because every later step publishes what the clone's branch holds.
            $size = $this->sizes->checkedSize($this->checkout->mirrorOf($request->project), $head->commit);

            if (null !== $size) {
                return $size;
            }

            $this->checkout->takeCheckedHead($request->project, $head, $request->directory);
        } catch (ExceptionInterface $stopped) {
            // Caught first, because a process failure's message names the whole command line.
            return $this->stoppedBy($stopped);
        } catch (BuildCheckoutFailed|ObjectIdMalformed|HandBackBranchRefused|HandBackNotChecked|RepositoryAttributesRefused $failure) {
            return $failure->getMessage();
        }

        return $result;
    }

    // The remainder with the bundle, because the build wrote both and a secret in either must stop the run before anything reaches the forge.
    private function resultOf(HandBack $handBack, ?BuildRemainder $remainder): AcceptedHandBack|RefusedHandBack
    {
        $result = $this->checks->check($handBack);

        if ($result instanceof RefusedHandBack || !$remainder instanceof BuildRemainder) {
            return $result;
        }

        $refusal = $this->checks->refusalOfRemainder($handBack, $remainder->title."\n\n".$remainder->body);

        return $refusal instanceof HandBackRefusal ? new RefusedHandBack($refusal) : $result;
    }

    private function stoppedBy(ExceptionInterface $stopped): string
    {
        return match (true) {
            $stopped instanceof ProcessTimedOutException => sprintf('the hand-back check timed out after %s seconds', $stopped->getExceededTimeout()),
            $stopped instanceof ProcessSignaledException => sprintf('the hand-back check was killed by signal %d', $stopped->getSignal()),
            default => 'the hand-back check could not run',
        };
    }
}
