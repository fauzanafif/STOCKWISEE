# STOCKWISE on PostgreSQL — setup, data move, rollback

STOCKWISE runs on PostgreSQL 18 (installed on this PC, Windows service `postgresql-x64-18`, port 5432).
The MySQL database `stockwise` (Laragon) is **kept untouched** as the rollback until the move is accepted.

## 1. Database and user (once, as the `postgres` superuser)

```sql
CREATE ROLE stockwise LOGIN PASSWORD '…';            -- choose the password, put it in backend/.env
CREATE DATABASE stockwise OWNER stockwise TEMPLATE template0 ENCODING 'UTF8'
       LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C';
CREATE DATABASE stockwise_test OWNER stockwise TEMPLATE template0 ENCODING 'UTF8'
       LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C';
```

ICU (`und`) sorts text the way MySQL's `utf8mb4_unicode_ci` did (alphabetical, upper / lower case together).

The copy below switches foreign-key checks off while it loads (`session_replication_role`), which needs a
superuser for that one run: either run it as `postgres`, or `ALTER ROLE stockwise SUPERUSER;` for the copy and
`ALTER ROLE stockwise NOSUPERUSER;` afterwards.

## Shortcut: steps 2 and 3 in one click

Fill `PG_USERNAME` / `PG_PASSWORD` (and `PG_HOST`, `PG_PORT`, `PG_DATABASE` if not the defaults) in `backend/.env`,
then double-click **`switch-to-postgres.bat`**. It copies, verifies row by row and only when everything is
identical switches the `DB_*` lines to PostgreSQL (the MySQL ones kept as `MYSQL_*`, the old file as
`.env.before-pgsql`). Then restart `start-server.bat`. Back to MySQL: `php artisan stockwise:switch-to-pgsql --rollback`.

## 2. Move the data (repeatable; MySQL is only read)

```sh
cd backend
# backup first (kept): C:\Users\user\Documents\stockwise-backups\
mysqldump -u root --single-transaction --hex-blob --routines --triggers stockwise > ..\..\stockwise-backups\stockwise_mysql_YYYYMMDD.sql

php artisan stockwise:pgsql-copy   --pg-database=stockwise --pg-username=postgres --pg-password=…   # add --fresh to redo
php -d memory_limit=3G artisan stockwise:pgsql-verify --pg-database=stockwise --pg-username=postgres --pg-password=…
```

`stockwise:pgsql-copy`:
- builds the schema from **exactly the migrations that ran on MySQL** (a migration pending on MySQL stays pending),
- re-creates the `accurate_*` archive tables (no migration makes them) from their MySQL definition,
- copies every table (booleans, binary, generated columns handled), sets every id sequence, then checks every
  foreign key.

`stockwise:pgsql-verify` compares every table: row count, lowest / highest id and a fingerprint of every value of
every row, plus business totals (stock, ledger, PO / SO money, UOM ratios, opname differences). It must end with
`… rows: identical.`

## 3. Switch the app

`backend/.env`:

```
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=stockwise
DB_USERNAME=stockwise
DB_PASSWORD=…
```

then `php artisan config:clear` and restart the server (`start-server.bat`). Nothing else changes: same frontend,
same URL (`http://10.10.20.14:8001`).

## 4. Rollback

Put the MySQL lines back in `backend/.env` (`DB_CONNECTION=mysql`, port 3306, `root`, database `stockwise`),
`php artisan config:clear`, restart. Note: what was entered while on PostgreSQL is then not in MySQL.

## 5. Tests

`phpunit.xml` runs the suite on PostgreSQL `stockwise_test` (127.0.0.1:5432, user `postgres`). Override from the
environment, e.g. `DB_USERNAME=stockwise DB_PASSWORD=… php artisan test`. `composer test:mysql` still runs them on
MySQL `stockwise_test`.

## What differs between MySQL and PostgreSQL (handled in the code)

| MySQL behaviour | On PostgreSQL | Where handled |
|---|---|---|
| `LIKE` ignores upper / lower case | `LIKE` minds the case | `CaseInsensitivePostgresGrammar` (`like` → `ilike`), `LooseSearch` |
| NULL first in an ascending sort | NULL last | same grammar adds `NULLS FIRST` / `NULLS LAST` to every `orderBy()` |
| `=` ignores case (`Fauzan` = `fauzan`) | exact | login and user uniqueness use `LOWER()` |
| trailing spaces ignored when comparing / grouping | significant | STPP choices merged in PHP |
| `SUM(bool)`, `MAX(bool)` | not allowed | `CASE WHEN … THEN 1 ELSE 0 END` |
| `FOR UPDATE` with an aggregate | not allowed | rows locked first, then read (BoM revision) |
| backticks, `"string"`, `IFNULL`, `DATE_FORMAT`, `substr(date)` | not valid | portable SQL / per-driver branch |
| unquoted `ITEMNO` finds column `ITEMNO` | folded to `itemno` | Accurate columns quoted by the grammar |
| tinyint 1 / 0 in JSON | `true` / `false` | same meaning; the frontend never compares to 1 / 0 |
