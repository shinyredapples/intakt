<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Contract;

use Intakt\Core\Git\Contract\RepositoryAttributesRefused;
use NoDiscard;

// An interface, because the build task checks what its job hands back and other modules may use only this module's contract.
interface HandBackChecks
{
    /**
     * @throws HandBackBranchRefused
     * @throws HandBackNotChecked
     * @throws RepositoryAttributesRefused
     */
    #[NoDiscard]
    public function check(HandBack $handBack): AcceptedHandBack|RefusedHandBack;

    // Apart from the bundle, because the pull request text never enters it and the forge's own scan knows no value a job held.
    /**
     * @throws HandBackNotChecked
     */
    #[NoDiscard]
    public function refusalOfText(HandBack $handBack, string $pullRequestText): ?HandBackRefusal;

    // The rules of the pull request text for the title and body of the work the build left out, because they go to the forge as an issue and no other check reads them.
    /**
     * @throws HandBackNotChecked
     */
    #[NoDiscard]
    public function refusalOfRemainder(HandBack $handBack, string $remainder): ?HandBackRefusal;
}
