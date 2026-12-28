<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;

final readonly class UnfiledCatchUpTasks
{
    // Before the run's id and without the reason, because a rejection is told once however often its reason changes.
    private const string STATE = 'catch_up_task_unfiled ';

    public function __construct(
        private DueCatchUps $due,
        private Notices $notices,
    ) {
    }

    // From the recorded failure and on each pass, because a worker that died after it recorded one told nobody and the next try can be an hour away; Notices pushes each only once.
    public function tellTheOwner(): void
    {
        foreach ($this->due->histories() as $catchUp) {
            $failure = $catchUp->owedTask()?->lastFailure;

            if ($failure instanceof CatchUpTaskUnfiled) {
                $this->notices->send($this->noticeOf($catchUp->due, $failure));
            }
        }
    }

    private function noticeOf(CatchUpDue $due, CatchUpTaskUnfiled $failure): Notice
    {
        $name = ChangeAddress::shortName($due->change);
        $message = sprintf('The task of the catch-up review of merged pull request %s of %s by %s is still not filed an hour or more after the review asked for changes; the merge stands: %s Reason: %s', $name, $due->project, $due->role, $due->change, $failure->reason);

        return new Notice(NoticeKind::Owner, $due->project, $name, self::STATE.$failure->run, $message);
    }
}
