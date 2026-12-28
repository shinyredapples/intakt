<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Review\Contract\BootHarness;
use Intakt\Core\Review\Contract\BootHarnessAtMain;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\EarlierReviewTokens;
use Intakt\Core\Review\Contract\EarlierRoundsOnHead;
use Intakt\Core\Review\Contract\HeadIdentity;
use Intakt\Core\Review\Contract\IdentityAtHead;
use Intakt\Core\Review\Contract\MainCommit;
use Intakt\Core\Review\Contract\ReviewTerms;
use Intakt\Core\Review\Contract\RoundVerdicts;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Contract\VerdictsOfRound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadMove;
use Intakt\Plugin\Forge\Contract\HeadMoveKind;
use Intakt\Plugin\Forge\Contract\HeadNotFetched;
use Override;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

// Judges with the real identity rules and clears the entity manager, because the real handlers of both queries do, for a round recorded on one identity; boots answer as scripted, both booted unless a test says otherwise.
final class StandingQueryBus implements MessageBusInterface
{
    /** @var list<VerdictsOfRound> */
    public array $asked = [];
    /** @var list<BootHarnessAtMain> */
    public array $bootedHeads = [];
    /** @var list<IdentityAtHead> */
    public array $identitiesAsked = [];
    public HeadMove $move;
    public bool $fetched = true;
    public BootOutcome $mainBoot;
    public BootOutcome $headBoot;
    public bool $headFetchable = true;
    public bool $gateDown = false;
    // What another worker does while the head boots, because the boot is long enough for a listing to close or move the pull request.
    public ?Closure $whileBooting = null;
    // The terms Review reads for the head now; the recorded ones unless a test changes the task, as an edit of the pull request text does.
    public ?ReviewTerms $termsNow = null;

    public function __construct(
        private readonly VerdictIdentity $recorded,
        private readonly EntityManagerInterface $entities,
    ) {
        $this->move = new HeadMove(HeadMoveKind::Unmoved, new Paths());
        $this->mainBoot = BootOutcome::booted();
        $this->headBoot = BootOutcome::booted();
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $answer = match (true) {
            $message instanceof IdentityAtHead => $this->identityAt($message),
            $message instanceof MainCommit => $this->mainCommit(),
            $message instanceof BootHarness => $this->mainBoot,
            $message instanceof BootHarnessAtMain => $this->bootHead($message),
            $message instanceof EarlierRoundsOnHead => new EarlierReviewTokens([]),
            default => $this->verdictsOf($message),
        };

        return new Envelope($message, [new HandledStamp($answer, 'handler')]);
    }

    // Fails when not fetched, because the local repository throws for a commit it lacks.
    private function identityAt(IdentityAtHead $query): HeadIdentity
    {
        $this->identitiesAsked[] = $query;

        if (!$this->fetched) {
            throw new ForgeReadFailed('The commit is not in the repository.');
        }

        $commits = new CommitRange($this->recorded->commits->base, $query->round->head);

        return new HeadIdentity(new VerdictIdentity($commits, $this->termsNow ?? $this->recorded->terms), $this->move);
    }

    private function mainCommit(): CommitId
    {
        return $this->gateDown ? throw new RuntimeException('The main commit cannot be read.') : $this->recorded->commits->base;
    }

    // Thrown as LocalGitForge throws a head its boot fetch cannot bring in, before the head counts as booted.
    private function bootHead(BootHarnessAtMain $query): BootOutcome
    {
        if (!$this->headFetchable) {
            throw new ForgeReadFailed('The head is not in the local repository.', 0, new HeadNotFetched($query->head->commit));
        }

        $this->bootedHeads[] = $query;
        ($this->whileBooting ?? static function (): void {})();

        return $this->headBoot;
    }

    private function verdictsOf(object $query): RoundVerdicts
    {
        assert($query instanceof VerdictsOfRound);
        $this->asked[] = $query;
        $this->entities->clear();

        return new RoundVerdicts($this->recorded->standingAt($query->current, $query->move), []);
    }
}
