## Symfony components

| Doctrine DBAL and Doctrine Migrations | the ledger keeps each task's shown build step in a derived table inside the append's transaction, under a `SELECT ... FOR UPDATE` lock of its mark row (DBAL, not the entity manager), and the board reads it with the other rows in one `UNION ALL` statement through the kind and position index; a migration creates the table with only the mark | in progress | #4829 (part #4834), `src/Core/Ledger/Infrastructure/CurrentBuildSteps.php`, `src/Core/Ledger/Infrastructure/DoctrineLedger.php`, `migrations/Version20261213100000.php` |
