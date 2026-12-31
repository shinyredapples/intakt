<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Watcher\Contract\ListedHead;

// What the owner is to be asked about: a pull request's head for the merge or a task's held commit for the push. One type, because both stand in one queue.
final readonly class QueuedRequest
{
    public function __construct(
        public ListedHead|HeldPush $about,
    ) {
    }

    // The issue tells a held push apart, because it has no pull request yet.
    public static function ofLine(PayloadFields $fields): self
    {
        $project = $fields->text('project') ?? '';
        $commit = $fields->text('head') ?? '';
        $issue = $fields->number('issue');

        return new self(null === $issue ? new ListedHead($project, $fields->text('change') ?? '', $commit) : new HeldPush($project, $issue, $commit));
    }

    // One per pull request and one per issue, whatever the commit. Encoded as a list, so no project name can end where the address begins, and with the issue as a number, so no address can read as one.
    public function key(): string
    {
        $change = $this->about instanceof HeldPush ? $this->about->issue : ChangeAddress::canonical($this->about->change);

        return json_encode([$this->about->project, $change], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function commit(): string
    {
        return $this->about instanceof HeldPush ? $this->about->commit : $this->about->head;
    }

    /**
     * @return array<string, int|string>
     */
    public function fields(): array
    {
        $change = $this->about instanceof HeldPush ? ['issue' => $this->about->issue] : ['change' => $this->about->change];

        return ['project' => $this->about->project, ...$change, 'head' => $this->commit()];
    }
}
