## Symfony components

| Process (audit of main) | Intakt's own `composer audit` of current main's lock file runs with an argument list, a 60-second timeout and an allowlist of variables (every other one is unset), so no login of the install reaches Composer | in progress | #5485 (part 1 of #5417), `src/Core/Maintainer/Infrastructure/ComposerAudit.php` |
| Lock (audit of main) | the watcher's tick audits a project's main under a per-project lock, tried without waiting and renewed before the record is written, so two overlapping ticks run one audit and write one `main_audited` line | in progress | #5485 (part 1 of #5417), `src/Core/Maintainer/UseCase/AuditMain/AuditMain.php` |
| Cache (looks at main's CI) | the pool `intakt.maintainer.main_audit_looks` keeps when a project's main is next due for a look, so its CI is read once in ten minutes instead of on every tick | in progress | #5485 (part 1 of #5417), `src/Core/Maintainer/UseCase/AuditMain/MainLooks.php` |
