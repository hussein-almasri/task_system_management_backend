# Migration baseline and existing database

The `2026_12_03_180000_create_domain_tables.php` migration is a baseline for a
clean, empty database. It creates domain tables that already exist in the
current application database but whose creation migrations are not recorded
there. Running `php artisan migrate` blindly against that existing database
will therefore fail when the pending baseline attempts to create those tables.

The existing database must not be reset, wiped, or replaced. A future
reconciliation procedure must first inspect
and verify actual schema parity, including columns, indexes, constraints, and
foreign keys, before recording the baseline migration as already applied. That
procedure must be separately reviewed and authorized; it is not performed by
this change.

The existing database has a duplicated unique index named
`department.name_2`. Do not remove it as part of baseline reconciliation. Its
removal requires a separately reviewed and authorized operation.

The three domain CHECK constraints are added with MariaDB/MySQL-specific raw
`ALTER TABLE ... ADD CONSTRAINT ... CHECK` statements, preserving their
existing allowed values. The migration skips these statements for SQLite,
where this ALTER form is unsupported. Consequently, this migration does not
create or enforce those CHECK constraints on SQLite. Validate their behavior
on MariaDB/MySQL when verifying the baseline.

For timestamp columns whose approved schema uses current-time defaults, the
migration uses Laravel's `useCurrent()` and `useCurrentOnUpdate()` modifiers
where applicable. MariaDB/MySQL can provide the `ON UPDATE CURRENT_TIMESTAMP`
behavior. SQLite has no equivalent automatic update clause; this migration does
not claim to provide that behavior on SQLite. Application-managed timestamp
updates continue to depend on Eloquent where it is used.
