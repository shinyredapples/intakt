Commit: Roll back the transaction when commit fails

Repository: doctrine/dbal, base branch 4.6.x, applies to 4d4b832fb

Title: Roll back the transaction when commit fails

|      Q       |   A
|------------- | -----------
| Type         | bug
| Fixed issues | <!-- none filed -->

#### Summary

Since #6545, `Connection::commit()` takes a failed commit as the end of the transaction. SQLite keeps the transaction open when it refuses a commit, and with PDO_OCI, PDO still reports one after Oracle has rolled it back. The next `beginTransaction()` then fails. On 4.6.0 with pdo_sqlite or sqlite3:

```php
$connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
$connection->executeStatement('PRAGMA foreign_keys = ON');
$connection->executeStatement(
    'CREATE TABLE t (id INTEGER PRIMARY KEY, p INTEGER REFERENCES t (id) DEFERRABLE INITIALLY DEFERRED)',
);

$connection->beginTransaction();
$connection->insert('t', ['id' => 1, 'p' => 2]);

try {
    $connection->commit(); // ForeignKeyConstraintViolationException
} catch (DriverException) {
}

$connection->isTransactionActive(); // false
$connection->rollBack();            // throws NoActiveTransaction
$connection->beginTransaction();    // throws DriverException
```

The fix is in the drivers, like #7550 for OCI8. If there is no transaction left to roll back, the rollback fails. That failure is ignored, so that the caller gets the reason for the failed commit.

When the connection is lost during the commit, which I simulated on PostgreSQL, MySQL, MariaDB, SQL Server and Oracle, the outcome is the same as before.

Not fixed: with pdo_sqlite on PHP 8.2 and 8.3, when the disk is full, SQLite has already rolled back but PDO still reports a transaction that it can't roll back.

Replaces #7633.
