<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\KeyRejected;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\ProviderFailedTransiently;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\ProviderRejectedTheKey;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorAccountOut;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Throwable;

#[AsAlias(Vendor::class)]
final readonly class AccountLimitedVendor implements Vendor
{
    public function __construct(
        #[Autowire(service: SymfonyAiVendor::class)]
        private Vendor $vendor,
        private TierResolver $resolver,
        private TierInvoker $tiers,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        return $this->onTheNextAccount(new StartedCall($project, $tier, $request->accounts?->except), fn (): VendorReview => $this->vendor->review($project, $tier, $request));
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return $this->onTheNextAccount(new StartedCall($project, self::VERDICT_STEP_TIER), fn (): VerdictStepCall => $this->vendor->verdictStep($project, $request));
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->vendor->mapsAModelTo($project, $tier);
    }

    /**
     * @template T of object
     *
     * @param Closure(): T $call
     *
     * @return T
     */
    private function onTheNextAccount(StartedCall $started, Closure $call): object
    {
        try {
            return $call();
        } catch (ProviderRateLimited|ProviderFailedTransiently $out) {
            throw $this->nextAccountOrWait($started, $out);
        } catch (ProviderRejectedTheKey $rejected) {
            throw $this->nextAccountOrSubstituteOrFailure($started, $rejected);
        }
    }

    // The account that failed is cooling down by now, so the wait is until any account the call may go to is free, not until that account's own reset; a transient failure waits too, because its account cools down like a limited one. A tier with substitutes starts again at once instead, in a new conversation on whichever provider is free then, or ends blocked when none is.
    private function nextAccountOrWait(StartedCall $started, ProviderRateLimited|ProviderFailedTransiently $out): VendorAccountOut|ProviderRateLimited
    {
        $carried = $this->carriedWait($out);
        // A wait no store holds is waited for with substitutes too, because the next selection reads the stores and would send to the limited model again at once.
        if (($carried->isInAStore ?? true) && $this->resolver->hasSubstitutes($started->project, $started->tier)) {
            return new VendorAccountOut($out);
        }

        // The model's own windows, because a limit read from a stream carries no wait.
        $wait = $carried->secondsUntilAnAccountIsFree ?? $this->tiers->secondsUntilFree($this->resolver->resolve($started->project, $started->tier), $started->except);

        return 0 === $wait ? new VendorAccountOut($out) : new ProviderRateLimited($wait, $out);
    }

    // The account failover read its wait from the account and the pinned provider windows in the same read that found no account free, so it is used as it is; the account cooldowns alone know nothing of a pinned provider and could read 0 while it still cools.
    private function carriedWait(Throwable $out): ?EveryAccountCoolingDown
    {
        for ($cause = $out->getPrevious(); $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof EveryAccountCoolingDown) {
                return $cause;
            }
        }

        return null;
    }

    // A rejected key ends the reviewer unless there is another account or a substitute to try, because it is the only failure that no wait overcomes. Only KeyRejected, which the account failover throws while another account is free, proves that another account of the provider is free; a cooldown reading is not that proof, so the rejected key is never called again at once.
    private function nextAccountOrSubstituteOrFailure(StartedCall $started, ProviderRejectedTheKey $rejected): VendorAccountOut|ProviderRejectedTheKey
    {
        if ($this->resolver->hasSubstitutes($started->project, $started->tier) || $rejected->getPrevious() instanceof KeyRejected) {
            return new VendorAccountOut($rejected);
        }

        return $rejected;
    }
}
