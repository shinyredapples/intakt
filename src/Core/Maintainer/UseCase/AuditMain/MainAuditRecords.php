<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use DateTimeZone;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Maintainer\Domain\Advisory;
use Intakt\Core\Maintainer\Domain\AdvisoryFinding;
use Intakt\Core\Maintainer\Domain\AuditState;
use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Core\Maintainer\Domain\MainAudit;

// One subject per project, so the state of its main is the newest row alone.
final readonly class MainAuditRecords
{
    public function __construct(private Ledger $ledger)
    {
    }

    // An audit that ran answers every failure of its commit up to the one it followed; a later failure may come from an advisory published since, and an unknown state answers none.
    public function settle(FailingAudit $failing): bool
    {
        $newest = $this->newestOn($failing);

        return $newest instanceof PayloadFields
            && in_array($newest->text('state'), [AuditState::Advisories->value, AuditState::NoAdvisories->value], true)
            && $newest->text('failed_at') >= $this->momentOf($failing);
    }

    // An unknown state is written once per failure and cause, because it is tried again at every look and an outage would otherwise fill the ledger with the same line.
    /**
     * @throws MainAuditNotRecorded
     */
    public function record(FailingAudit $failing, MainAudit $audit): void
    {
        if ($this->alreadySays($failing, $audit)) {
            return;
        }

        $payload = json_encode([
            'project' => $failing->project,
            'main' => $failing->main->hash,
            'failed_at' => $this->momentOf($failing),
            'state' => $audit->state->value,
            'advisories' => array_map(static fn (Advisory $advisory): array => ['id' => $advisory->id, 'package' => $advisory->package], $audit->advisories),
            'cause' => $audit->cause?->value,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent(LedgerEventKind::MainAudited, $payload, $this->subjectOf($failing)));

        if (!$appended->succeeded()) {
            throw MainAuditNotRecorded::because($appended->failure ?? 'no reason given');
        }
    }

    // Read back from the record and not handed over by the audit, so a filing that failed is tried again without a second audit. None also for a record that names an advisory it cannot give back, because an issue for a part of the set would read as the whole.
    public function findingOn(FailingAudit $failing): ?AdvisoryFinding
    {
        $newest = $this->newestOn($failing);
        $failedAt = $newest?->text('failed_at');

        if (!$newest instanceof PayloadFields || null === $failedAt || AuditState::Advisories->value !== $newest->text('state')) {
            return null;
        }

        $listed = array_map($this->advisoryIn(...), $newest->each('advisories'));
        $advisories = array_values(array_filter($listed, static fn (?Advisory $advisory): bool => $advisory instanceof Advisory));

        return [] === $advisories || count($advisories) !== count($listed) ? null : new AdvisoryFinding($failing->project, $failing->main, $failedAt, $advisories);
    }

    private function newestOn(FailingAudit $failing): ?PayloadFields
    {
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::MainAudited, $this->subjectOf($failing));
        $fields = $newest instanceof RecordedEvent ? PayloadFields::of($newest) : null;

        return $failing->main->hash === $fields?->text('main') ? $fields : null;
    }

    // In UTC, so two moments compare as texts.
    private function momentOf(FailingAudit $failing): string
    {
        return $failing->failedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }

    private function alreadySays(FailingAudit $failing, MainAudit $audit): bool
    {
        $newest = $this->newestOn($failing);

        return AuditState::Unknown === $audit->state
            && [AuditState::Unknown->value, $audit->cause?->value, $this->momentOf($failing)] === [$newest?->text('state'), $newest?->text('cause'), $newest?->text('failed_at')];
    }

    private function subjectOf(FailingAudit $failing): string
    {
        return 'main-audit:'.$failing->project;
    }

    private function advisoryIn(PayloadFields $entry): ?Advisory
    {
        [$id, $package] = [$entry->text('id'), $entry->text('package')];

        return null === $id || null === $package ? null : new Advisory($id, $package);
    }
}
