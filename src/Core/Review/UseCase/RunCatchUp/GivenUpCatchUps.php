<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;

final readonly class GivenUpCatchUps
{
    // Before the reviewer's id, because one pull request can have a given-up catch-up of each reviewer and each is a notice of its own.
    private const string STATE = 'catch_up_given_up ';

    public function __construct(
        private DueCatchUps $due,
        private Notices $notices,
    ) {
    }

    // Every one on each pass, because a worker that died after it recorded the last failure told nobody; Notices pushes each only once.
    public function tellTheOwner(): void
    {
        foreach ($this->due->histories() as $catchUp) {
            if ($catchUp->isGivenUp()) {
                $this->notices->send($this->noticeOf($catchUp->due));
            }
        }
    }

    private function noticeOf(CatchUpDue $due): Notice
    {
        $name = ChangeAddress::shortName($due->change);
        $message = sprintf('The catch-up review of merged pull request %s of %s by %s failed three times and is given up; the merge stands: %s', $name, $due->project, $due->role, $due->change);

        return new Notice(NoticeKind::Owner, $due->project, $name, self::STATE.$due->reviewer, $message);
    }
}
