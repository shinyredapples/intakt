## Persistence

SQLite by default (`DATABASE_URL` in `.env`). MySQL, MariaDB and PostgreSQL are supported targets: the `persistence-engine` job in `.github/workflows/ci.yml` runs `vendor/bin/phpunit --group persistence` on MySQL, MariaDB and PostgreSQL, in the versions `.github/ci/databases.Dockerfile` pins. It is a matrix of one job per engine, and two for PostgreSQL that share its test files (`.github/ci/persistence-part.sh`), each with only its own service container, its data directory on a tmpfs, reached by the service name `database`, no password; one step runs the engine through `.github/ci/persistence-engines.sh`.

The `persistence` job is the one required status and fails when any engine job does not succeed.

It is a matrix because the engines competed for one runner when one job ran all three at once (run 48974588347: MySQL 11:05, PostgreSQL 10:54, MariaDB 6:35). The test environment appends `_test` to the database name, so the URL names `intakt` and the service creates `intakt_test`. On a pull request the engines run only when the `changes` job finds the change touches persistence.

That is a path under `src/Core/Ledger/`, `src/Core/Platform/` (the database platform and server version), `migrations/`, `tests/Core/Ledger/`, `tests/Core/Platform/`, Doctrine's configuration, the Composer files, `phpunit.dist.xml`, `tests/Application/MigrationsMatchMappingTest.php`, the helpers the persistence tests start from (`tests/Application/EmptyDatabase.php` and `tests/Application/MigratedDatabase.php`), the test SQLite middleware (`tests/Support/UnsyncedSqlite.php`, `tests/Support/UnsyncedSqliteDriver.php` and `tests/Support/services.yaml`, which tags it for every engine), `.github/workflows/` or `.github/ci/`, an added line naming Doctrine in `src/`, or a test it adds, removes or edits in the `persistence` group (a changed line or file under `tests/` naming `Group('persistence')`).

`.github/ci/persistence-needed.sh` decides, with rename detection off so a renamed file counts under its old path too, and its diffs are saved and must succeed first, so a failure fails the `changes` job and the run rather than reading as untouched. A full push run on main always runs them.

A push to main whose commit passed `ci.yml` as the head of a pull request into main skips them (see the `main` bullet of [CI](ci.md)), so a change a pull-request filter misses is caught by the nightly full run on main or the next direct push or release commit. `bin/check` still runs the whole suite on SQLite.

In the test environment every SQLite connection of the container runs `PRAGMA synchronous = OFF` when it connects (`tests/Support/UnsyncedSqlite.php`, a DBAL middleware that `tests/Support/services.yaml` tags `doctrine.middleware`; a connection to another engine is left as it is), so a test does not wait for the disk after each statement on its scratch database file.

A persistence test starts from `EmptyDatabase::rowsIn()` (`tests/Application/EmptyDatabase.php`), which on SQLite keeps the mapped tables of the scratch database and deletes their rows (children first is not needed, foreign keys are off during the delete and back to their earlier setting afterwards, also when a delete fails, and the identity counters restart), instead of dropping and creating the 27 tables for every test.

It rebuilds the schema when the current mapping's create statements (`SchemaTool::getCreateSchemaSql()`) or the table and index definitions in `sqlite_master` differ from those of its last build, whose fingerprint of both it keeps in the file's `PRAGMA user_version` (a new file, a changed mapping, a dropped column, a schema a migration test left).

It quotes the table and trigger names it deletes from and drops through the platform. The migration tests still start from `EmptyDatabase::in()`, the full drop; a test that needs only the mapped tables never drops and creates them itself, because on a database server that takes longer than most tests. No wrapping transaction is used, so a test of a rollback sees a real one.

On MySQL and MariaDB it keeps the tables too (`tests/Application/KeptMysqlSchema.php`), because about 2,900 rebuilds took half of a MySQL run. It rebuilds the schema at the start of a run and when a table's `SHOW CREATE TABLE`, a trigger or the list of tables differs from its last build, whose fingerprint it keeps in a file in the system's temporary directory, named by a hash of the server and the database.

The reset touches nothing on the server outside the test database, and a file that is missing or out of date only costs a rebuild.

Otherwise it truncates only the tables that hold rows or whose identity counter moved. It truncates instead of deleting, because the marked rows a delete leaves would hold gap locks that the lock tests would meet.

On PostgreSQL it keeps the tables as well (`tests/Application/KeptPostgresqlSchema.php`), because about 3,470 rebuilds took more than a quarter of a run. It reads the columns, indexes, constraints, triggers (the internal ones that enforce foreign keys too) and comments of every table and the settings of every sequence from the system catalog, and rebuilds at the start of a run and when they differ from the last build.

Its fingerprint file is the one MySQL uses (`tests/Application/SchemaFingerprintFile.php`), which also names the run: the mapping can only change between two runs, and building its create statements took three quarters of a reset.

Otherwise it truncates only the tables whose file holds a page (`pg_relation_size()`), together with the tables that reference them, and restarts every sequence. A stored row takes at least one page and a truncate leaves none, so one catalog query finds them; asking every table for a row took a quarter of each reset, all of it planning.

The whole test database belongs to the tests: a rebuild drops the tables of every schema in it, so a truncate that follows a foreign key into another schema empties nothing a rebuild would keep.

On MySQL, MariaDB and PostgreSQL, `SchemaRebuildTime` (`tests/Application/SchemaRebuildTime.php`) times each rebuild with `hrtime()`, a monotonic counter that a wall-clock step cannot skew, and appends the microseconds to a temporary file named in `INTAKT_SCHEMA_REBUILD_TIME`, so isolated tests in their own process add to the same total.

The test bootstrap (`tests/bootstrap.php`) names the file and registers a shutdown function before any test, so an isolated first rebuild still adds to the PHPUnit process's total; the first rebuild creates the file, and the shutdown function after PHPUnit's summary writes the total and count to stderr once and removes the file.

The report never throws, so PHPUnit's exit status stays; an unreadable file prints a line saying so. `.github/ci/persistence-engines.sh` prints each engine's output, stderr included, in its own log group, so each engine reports once there. SQLite runs record nothing. The first build of each run is counted with the rebuilds a changed schema forced.

`doctrine.dbal.server_version` comes from the `postgresql_server_version` env var processor (`src/Core/Platform/Infrastructure/PostgreSqlServerVersion.php`) applied to `DATABASE_URL`: a PostgreSQL URL (driver `pdo_pgsql`, or `pgsql` through `?driver=pgsql`) gets `12`, the version of DBAL 4's newest PostgreSQL platform, and any other URL none, so MySQL, MariaDB and SQLite detect the server on the first connection. DoctrineBundle picks a platform before it connects and refuses an empty PostgreSQL version (`upstream/doctrine-bundle-postgresql-empty-server-version`); `tests/Core/Platform/PostgreSqlServerVersionTest.php` builds the test connection for both PostgreSQL drivers and for MySQL.

`migrations/` is in Composer's `autoload-dev` (`DoctrineMigrations\`), so tests and static analysis name a migration class directly; the migrations bundle still finds migrations by path. `config/packages/doctrine.yaml` sets the ORM's `use_schema_editor_api` to true: Doctrine ORM 3.8 deprecates schema generation without the schema editor API (`tests/Application/KernelTest.php` checks that the entity manager's `SchemaTool` triggers no such deprecation).

Use the PDO driver for SQLite (`sqlite://`, the default). With DBAL's native driver (`sqlite3://`) on PHP before 8.6, a uuid that holds a NUL byte reads back cut and raises `ValueNotConvertible`: Symfony binds a uuid as text, and PHP cut text at the first NUL byte until php/php-src commit `0d7e5353` (pull request 20704, first released in PHP 8.6.0).
