<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use LogicException;

// Kept from the listing until the head is settled, because an unchanged listing names no pull request, so a head still waiting for its CI or for a start that failed is read again from here.
#[ORM\Entity]
#[ORM\Table(name: 'watcher_pending_head')]
final class PendingHead
{
    // Text because the platforms' datetime columns keep whole seconds, as in SeenChange.
    private const string MOMENT = 'Y-m-d H:i:s.u';

    #[ORM\Id]
    #[ORM\Column(name: 'change_ref', length: 255)]
    private readonly string $change;

    #[ORM\Column(length: 64)]
    private string $head;

    #[ORM\Column(name: 'updated_at', length: 26)]
    private string $updatedAt;

    #[ORM\Column(name: 'read_again_at', length: 26)]
    private string $readAgainAt;

    #[ORM\Column(options: ['default' => 0])]
    private int $failures;

    // The first of an unbroken run of waits for this head's commit to reach the clone, so the warning counts the wait and not the pull request's last update (#4724); empty while it does not wait.
    #[ORM\Column(name: 'waiting_since', length: 26, options: ['default' => ''])]
    private string $waitingSince = '';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private readonly string $project,
        OpenChange $waiting,
        DateTimeImmutable $readAgainAt,
    ) {
        $this->change = $waiting->id->value;
        $this->listed($waiting, $readAgainAt);
    }

    public function wait(OpenChange $waiting, DateTimeImmutable $readAgainAt): void
    {
        // Kept for the same commit, because an edit of the pull request lists the head again without moving it, and the board counts that wait on (#4724).
        if ($this->head !== $waiting->head->hash) {
            $this->waitingSince = '';
        }

        $this->listed($waiting, $readAgainAt);
    }

    public function waitingSinceOf(OpenChange $head): ?DateTimeImmutable
    {
        return $head->head->hash === $this->head && '' !== $this->waitingSince ? $this->parse($this->waitingSince) : null;
    }

    public function failuresOf(OpenChange $head): int
    {
        return $head->head->hash === $this->head ? $this->failures : 0;
    }

    public function project(): string
    {
        return $this->project;
    }

    public function change(): string
    {
        return $this->change;
    }

    // Public so a read-again time can be written with one conditional statement in the stored form.
    public static function momentOf(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format(self::MOMENT);
    }

    public function isDueAt(DateTimeImmutable $now): bool
    {
        return $this->readAgainAt <= self::momentOf($now);
    }

    public function openChange(): OpenChange
    {
        return new OpenChange(new ChangeId($this->change), new CommitId($this->head), $this->parse($this->updatedAt));
    }

    private function listed(OpenChange $waiting, DateTimeImmutable $readAgainAt): void
    {
        $this->head = $waiting->head->hash;
        $this->updatedAt = self::momentOf($waiting->updatedAt);
        $this->readAgainAt = self::momentOf($readAgainAt);
        // Counted anew, because a head the listing names again has moved or been touched since it last failed.
        $this->failures = 0;
    }

    private function parse(string $moment): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(self::MOMENT, $moment, new DateTimeZone('UTC'));

        return false === $parsed ? throw new LogicException('A stored moment is unreadable.') : $parsed;
    }
}
