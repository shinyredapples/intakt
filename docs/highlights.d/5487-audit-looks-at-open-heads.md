## Symfony components

| Cache (looks at main's CI) | the pool `intakt.maintainer.main_audit_looks` keeps when a project's main is next due for a look, so main's CI, and the CI of the open pull requests while main's shows no audit failure, is read once in ten minutes instead of on every tick | in progress | #5487 (part 3 of #5417), `src/Core/Maintainer/UseCase/AuditMain/MainLooks.php` |
