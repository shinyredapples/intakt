<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\UseCase\ApprovePush;

use Intakt\Core\Git\Contract\RevisedCommit;
use Intakt\Core\Git\Contract\UnchangedFloorPaths;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\ChangeNotShown;
use Intakt\Plugin\GitHubForge\Domain\IssueComment;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\UnchangedFloors;
use Intakt\Plugin\GitHubForge\Infrastructure\SecretScan;

// The request of a held commit as the issue holds it, or the one to post there, with the floor paths that stayed since the owner's last answer.
final readonly class RequestOnIssue
{
    public function __construct(
        private PushRequest $request,
        private OwnerPushAnswer $answer,
        private UnchangedFloorPaths $unchanged,
        private SecretScan $secrets,
    ) {
    }

    // A posted request is rebuilt from the answered commit it names and not from the newest answer, because an answer given since would change its text and the owner's approval would then match no request.
    /**
     * @param list<IssueComment> $comments
     *
     * @return array{string, ?int} the text, and the place of the comment that holds exactly it
     *
     * @throws ChangeNotShown
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(HeldRevision $held, array $comments): array
    {
        foreach ($comments as $place => $comment) {
            if ($this->commitAskedBy($comment) !== $held->change->commit) {
                continue;
            }

            $text = $this->text($held, $this->request->answeredNamedIn($comment->body));
            if ($text === $comment->body) {
                return [$text, $place];
            }
        }

        return [$this->text($held, $this->answer->newestAnswered($comments, $this->earlierRequests($held, $comments))), null];
    }

    // Only the request exactly as built, never edited, counts, because the owner approves the diff the issue shows, and an admin can replace or edit a comment of the App.
    /**
     * @param list<IssueComment> $comments
     */
    public function placeOf(string $text, array $comments): ?int
    {
        return array_find_key($comments, fn (IssueComment $comment): bool => null !== $this->commitAskedBy($comment) && $text === $comment->body);
    }

    private function commitAskedBy(IssueComment $comment): ?string
    {
        return $comment->byThisApp && null === $comment->editedAt ? $this->request->commitAskedIn($comment->body) : null;
    }

    /**
     * @throws ChangeNotShown
     */
    private function text(HeldRevision $held, ?string $answered): string
    {
        $unchanged = null === $answered ? null : new UnchangedFloors($answered, $this->unchanged->of(new RevisedCommit($held->issue->project, $held->repository, $held->change->commit), $answered));
        $text = $this->request->for($held->change, $held->scan, $unchanged);

        // The diff is the builder's text, and an issue comment is public, so a credential in it is never posted.
        return $this->secrets->findsSecretIn($text) ? throw ChangeNotShown::because('the diff holds text the secret scan finds, so it is not posted') : $text;
    }

    /**
     * @param list<IssueComment> $comments
     *
     * @return array<string, int> the place of the first request for each other commit of the issue
     */
    private function earlierRequests(HeldRevision $held, array $comments): array
    {
        $places = [];
        foreach ($comments as $place => $comment) {
            $commit = $this->commitAskedBy($comment);
            if (null !== $commit && $commit !== $held->change->commit) {
                $places[$commit] ??= $place;
            }
        }

        return $places;
    }
}
