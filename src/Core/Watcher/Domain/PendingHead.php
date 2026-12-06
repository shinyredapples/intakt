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

    #[ORM\Column(name: 'pending_since', length: 26, options: ['default' => ''])]
    private string $pendingSince;

    // Kept with the commit it was for, because a listing that moves the row to another commit writes only what it changed and must not pass this nudge on.
    #[ORM\Column(name: 'nudged_head', length: 64, options: ['default' => ''])]
    private string $nudgedHead = '';

    #[ORM\Column(name: 'nudged_at', length: 26, options: ['default' => ''])]
    private string $nudgedAt = '';

    // Kept on the row instead of removing it, because a listing that names the same commit again must not nudge it and hand it over a second time.
    #[ORM\Column(name: 'handed_over_head', length: 64, options: ['default' => ''])]
    private string $handedOverHead = '';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private readonly string $project,
        OpenChange $waiting,
        DateTimeImmutable $readAgainAt,
    ) {
        $this->change = $waiting->id->value;
        $this->head = $waiting->head->hash;
        $this->startWait($readAgainAt);
        $this->wait($waiting, $readAgainAt);
    }

    public function wait(OpenChange $waiting, DateTimeImmutable $readAgainAt): void
    {
        // Started anew only for another commit, because a listing that touches the same head must not restart its wait for CI.
        if ($this->head !== $waiting->head->hash) {
            $this->startWait($readAgainAt);
        }

        $this->head = $waiting->head->hash;
        $this->updatedAt = self::momentOf($waiting->updatedAt);
        $this->readAgainAt = self::momentOf($readAgainAt);
        // Counted anew, because a head the listing names again has moved or been touched since it last failed.
        $this->failures = 0;
    }

    public function waitAt(DateTimeImmutable $now): CiWait
    {
        $nudged = $this->head === $this->nudgedHead && '' !== $this->nudgedAt ? $this->parse($this->nudgedAt) : null;
        // The read-again time stands in for a row a worker of the previous release queued, because it writes no start of the wait.
        $since = '' === $this->pendingSince ? $this->readAgainAt : $this->pendingSince;

        return new CiWait($this->parse($since), $nudged, $now);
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
        return $this->head !== $this->handedOverHead && $this->readAgainAt <= self::momentOf($now);
    }

    public function openChange(): OpenChange
    {
        return new OpenChange(new ChangeId($this->change), new CommitId($this->head), $this->parse($this->updatedAt));
    }

    private function startWait(DateTimeImmutable $since): void
    {
        $this->pendingSince = self::momentOf($since);
    }

    private function parse(string $moment): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(self::MOMENT, $moment, new DateTimeZone('UTC'));

        return false === $parsed ? throw new LogicException('A stored moment is unreadable.') : $parsed;
    }
}
