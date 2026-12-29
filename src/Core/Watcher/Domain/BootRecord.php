<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use DateInterval;
use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\BootState;
use Intakt\Plugin\Forge\Contract\CommitId;

// Only read through the entity manager: a record is written with one insert on the connection, because a flush on the ledger's shared manager closes it when two workers store the same key.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class BootRecord
{
    public const string TABLE = 'watcher_boot_result';

    // Short, because a crash and a refused download are not main's fault: it holds off a repeated `composer install` for a few minutes and then main boots again.
    public const string BACK_OFF = 'PT5M';

    public const string DOWNLOAD_REFUSED = 'download_refused';

    public const string FIRST_TIMEOUT = 'first_timeout';

    public const string CANARY_CLAIMED_AT = 'canary_claimed_at';

    public const string DATE_TYPE = 'utc_datetime_immutable';

    #[ORM\Id]
    #[ORM\Column(length: 255)]
    private string $project;

    #[ORM\Id]
    #[ORM\Column(name: 'main_commit', length: 64)]
    private string $main;

    #[ORM\Id]
    #[ORM\Column(name: 'tool_fingerprint', length: 255)]
    private string $toolFingerprint;

    #[ORM\Column(length: 16, enumType: BootState::class)]
    private BootState $state;

    #[ORM\Column(type: 'text')]
    private string $reason;

    // Kept with the row, because the owner alert of a failed main must survive a ledger that refuses it and still come only once.
    #[ORM\Column(name: 'alert_pending', options: ['default' => false])]
    private bool $alertPending;

    // Beside the state and not a state of its own, because a release before this column must still read the row after a rollback.
    #[ORM\Column(name: self::DOWNLOAD_REFUSED, options: ['default' => false])]
    private bool $downloadRefused;

    // On a crash or a refused download that replaced the first timeout too, because otherwise a second one after it would count as a first again; never on a lasting result, because nothing follows that one.
    #[ORM\Column(name: self::FIRST_TIMEOUT, options: ['default' => false])]
    private bool $firstTimeout;

    // Set on a booted row's insert, because only one worker wins that insert, so main's canary runs once (MainCanaryClaims).
    #[ORM\Column(name: self::CANARY_CLAIMED_AT, type: self::DATE_TYPE, nullable: true)]
    private ?DateTimeImmutable $canaryClaimedAt;

    public function __construct(
        BootKey $key,
        BootOutcome $outcome,
        #[ORM\Column(name: 'recorded_at', type: 'utc_datetime_immutable')]
        private DateTimeImmutable $recordedAt,
        ?self $replaced = null,
    ) {
        $timedOutBefore = $replaced instanceof self && $replaced->firstTimeout;
        $this->project = $key->project;
        $this->main = $key->main->hash;
        $this->toolFingerprint = $key->toolFingerprint;
        $this->state = $outcome->state;
        $this->reason = $outcome->reason;
        $this->downloadRefused = $outcome->downloadRefused;
        $this->firstTimeout = $outcome->isTemporary() ? $timedOutBefore : !$timedOutBefore && BootState::Failed === $outcome->state && FailedBoot::of($outcome)->isEmptyLogTimeout();
        $this->alertPending = BootState::Failed === $outcome->state && !$this->isTemporary();
        $this->canaryClaimedAt = BootState::Booted === $outcome->state ? $recordedAt : null;
    }

    /**
     * @return array{project: string, main_commit: string, tool_fingerprint: string, state: string, reason: string, alert_pending: bool, download_refused: bool, first_timeout: bool, recorded_at: DateTimeImmutable, canary_claimed_at: ?DateTimeImmutable}
     */
    public function row(): array
    {
        return ['project' => $this->project, 'main_commit' => $this->main, 'tool_fingerprint' => $this->toolFingerprint, 'state' => $this->state->value, 'reason' => $this->reason, 'alert_pending' => $this->alertPending, self::DOWNLOAD_REFUSED => $this->downloadRefused, self::FIRST_TIMEOUT => $this->firstTimeout, 'recorded_at' => $this->recordedAt, self::CANARY_CLAIMED_AT => $this->canaryClaimedAt];
    }

    /**
     * @return array{alert_pending: string, download_refused: string, first_timeout: string, recorded_at: string, canary_claimed_at: string}
     */
    public static function rowTypes(): array
    {
        return ['alert_pending' => 'boolean', self::DOWNLOAD_REFUSED => 'boolean', self::FIRST_TIMEOUT => 'boolean', 'recorded_at' => self::DATE_TYPE, self::CANARY_CLAIMED_AT => self::DATE_TYPE];
    }

    /**
     * @return array{project: string, main_commit: string, tool_fingerprint: string}
     */
    public static function keyRow(BootKey $key): array
    {
        return ['project' => $key->project, 'main_commit' => $key->main->hash, 'tool_fingerprint' => $key->toolFingerprint];
    }

    public function alertPending(): bool
    {
        return $this->alertPending;
    }

    public function key(): BootKey
    {
        return new BootKey($this->project, new CommitId($this->main), $this->toolFingerprint);
    }

    public function outcome(): BootOutcome
    {
        return match ($this->state) {
            BootState::Booted => BootOutcome::booted(),
            BootState::Failed => $this->downloadRefused ? BootOutcome::failedDownload($this->reason) : BootOutcome::failed($this->reason),
            BootState::Crashed => BootOutcome::crashed($this->reason),
        };
    }

    public function answersAt(DateTimeImmutable $now): bool
    {
        return !$this->isTemporary() || $this->recordedAt->add(new DateInterval(self::BACK_OFF)) > $now;
    }

    // Beside the outcome's own rule, because a first timeout is temporary only by what this pair stored before, which one boot cannot know (issue #6166).
    public function isTemporary(): bool
    {
        return $this->firstTimeout || $this->outcome()->isTemporary();
    }

    public function isFirstTimeout(): bool
    {
        return $this->firstTimeout && !$this->outcome()->isTemporary();
    }

    // False for a temporary result of a worker that never saw the first timeout, because storing it would give main a second retry.
    public function mayReplaceAFirstTimeout(): bool
    {
        return !$this->isTemporary() || $this->firstTimeout && $this->outcome()->isTemporary();
    }

    public function recordedAt(): DateTimeImmutable
    {
        return $this->recordedAt;
    }
}
