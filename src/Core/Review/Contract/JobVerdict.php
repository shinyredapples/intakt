<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use RuntimeException;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// What a review job hands the vendor beside the verdict, because the vendor decides whether an approve counts and settles the usage, and no platform call of its own shows either for a job.
#[Exclude]
final readonly class JobVerdict
{
    /**
     * @param list<TokenUsageInterface> $usage
     */
    public function __construct(
        // The refusal of an answer that is no verdict, or the failure of a CLI that ran, is kept here instead of thrown, so the usage the job reported, or that it reported none, is recorded all the same.
        private Verdict|RuntimeException $answer,
        // From the job CLI's own events and the head's tree, because the model's text could claim a read it never made and a link could lead out of the checkout.
        public bool $readTheCheckout,
        // Empty when the CLI reported none, so the vendor can leave the call unsettled instead of settling zero.
        public array $usage,
        public ?Account $account,
        // Whether the answer's typed citations name a line the diff it was given adds or removes, the proof of a job whose CLI has no tool that reads a file; false when nothing shows it, so a caller that leaves it out proves nothing.
        public bool $citedAChangedLine = false,
    ) {
    }

    /**
     * @throws RuntimeException
     */
    public function verdict(): Verdict
    {
        return $this->answer instanceof Verdict ? $this->answer : throw $this->answer;
    }

    // By the provider that answered, because each kind of job shows another proof that it read the change: a Claude Code job's CLI reads files and its events show it, a Codex job has no file tool and gets the diff in its prompt, so only its citation of a line that diff adds shows it.
    public function counted(Verdict $verdict, Provider $provider): Verdict
    {
        // Proved as an approval would be, never refused, because a dissent without a proof still asks for changes; it only cannot converge.
        if ($verdict->mayConverge()) {
            $read = Provider::Codex === $provider ? $this->citedAChangedLine : $this->readTheCheckout;

            return $read ? $verdict->provedBy(Provider::Codex === $provider ? ApprovalProof::ChangeCited : ApprovalProof::CheckoutRead) : $verdict;
        }

        if (!$verdict->mayCountAsApproval()) {
            return $verdict;
        }

        if (Provider::Codex === $provider) {
            return $this->citedAChangedLine ? $verdict->provedBy(ApprovalProof::ChangeCited) : Verdict::uncitedApproval();
        }

        return $this->readTheCheckout ? $verdict->provedBy(ApprovalProof::CheckoutRead) : Verdict::unreadApproval();
    }
}
