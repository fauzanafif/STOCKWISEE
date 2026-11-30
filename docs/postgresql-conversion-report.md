# MySQL → PostgreSQL conversion — report (2026-11-28 / 30)

Same STOCKWISE application, same features and workflows; the database engine changes. Setup, data move and
rollback: [`postgresql-setup.md`](postgresql-setup.md).

## Status

| Step | State |
|---|---|
| MySQL backup | ✅ `C:\Users\user\Documents\stockwise-backups\stockwise_mysql_20261128_095936.sql`, restored into a scratch database and compared: 164 tables, 1,462,647 rows, 0 differences |
| PostgreSQL schema | ✅ from the migrations that ran on MySQL (165 migration files run cleanly on an empty PostgreSQL) |
| Data copy | ✅ rehearsed: 170 tables, 1,462,667 rows copied in ~100 s, every foreign key holds |
| Data check | ✅ row-by-row fingerprint of every table identical; stock, ledger, PO / SO money, UOM ratios, opname differences identical |
| Application | ✅ 190 / 190 GET endpoints answer the same on MySQL and PostgreSQL for the same data |
| Backend tests | ✅ 582 / 582 on PostgreSQL (none skipped); on MySQL (rollback) 575 / 582 in the full run; the other 7 were fixed and rerun on their own (4 pass, 3 skipped: they create tables inside the test transaction) |
| Frontend tests | ✅ 134 / 134, typecheck clean |
| Searches | ✅ 408 lower-case searches on every list: same results on MySQL and PostgreSQL |
| Accurate / Firebird | ✅ the sync agent and every sync trigger were removed (2026-11-28); Accurate data stays as an archive |
| **Live switch** | ⏳ waits for the password of the PostgreSQL service on this PC (port 5432) — never guessed or reset |

The rehearsal ran on a private PostgreSQL 18 cluster (port 5433) built for the purpose, with the same ICU
collation the real database gets.

## Defects found and fixed

| # | Severity | Defect | Fix |
|---|---|---|---|
| 1 | High | Every search (`like`) became case-sensitive: "pulpen" would not find "PULPEN" | `CaseInsensitivePostgresGrammar`: `like` → `ilike`; `LooseSearch` uses `ILIKE` |
| 2 | High | Stock checks failed (`MAX(stock_known)` of a boolean): item request handover, MRP, ledger, analysis | `MAX(CASE WHEN stock_known THEN 1 ELSE 0 END)` (5 places) |
| 3 | High | A stock opname line could not be saved: `difference` NOT NULL and 14,2 instead of 18,4 | migration builds the generated column as on MySQL (nullable, 18,4) |
| 4 | High | New BoM failed: `FOR UPDATE` with `MAX()` | rows locked first, highest revision read after |
| 5 | High | Login became case-sensitive ("Fauzan" ≠ "fauzan") | `LOWER()` on both sides; username / e-mail unique in any case |
| 6 | High | The 20 `accurate_*` archive tables are made by no migration: a plain migrate would lose them | the copy re-creates them from their MySQL definition |
| 7 | High | (made while removing the agent) Accurate sync history answered 500: `batchSummary()` deleted with `store()` | restored; `SyncHistoryArchiveTest` added |
| 8 | Medium | Opname dashboard: `substr()` of a date | `substr(CAST(… AS CHAR(10)), 1, 7)` |
| 9 | Medium | Serial numbers / PO on order: unquoted upper-case Accurate columns (`h.SNSIGN`) | quoted by the driver's grammar |
| 10 | Medium | Live refresh: backtick alias, `SUM(status = 'WAITING')` | grammar-quoted alias, `CASE WHEN` |
| 11 | Medium | Dashboard month chart: `DATE_FORMAT` | `to_char` branch |
| 12 | Medium | `"string"` literals in raw SQL (stock card search, dashboard category) | single quotes |
| 13 | Medium | Fresh install fails on MySQL **and** PostgreSQL: FK dropped by a guessed name after a table rename | dropped by its real name |
| 14 | Medium | `enum()->change()` unsupported on PostgreSQL | CHECK constraint replaced on PostgreSQL |
| 15 | Medium | Dummy-data cleanup read MySQL's `information_schema` | Laravel schema builder (works on both); its test now runs |
| 16 | Low | NULL sorted last instead of first | grammar adds `NULLS FIRST` / `NULLS LAST` to every `orderBy()` |
| 17 | Low | Lists with equal values in a different order (12 queries without a tie-breaker) | tie-breakers (id, code, name) |
| 18 | Low | STPP choices: "VALEN" and "VALEN " shown twice | merged in PHP, case and spaces ignored |
| 19 | Low | Exports printed "Dicetak" in UTC (03:04 instead of 10:04) | Asia/Jakarta |
| 20 | Critical | (found 2026-11-30, not from this work) `ReceiptConversion.php` had a broken docblock: PHP parse error, every Receipt (RI) creation answered 500 on the live server | docblock closed again; every PHP file of the project linted clean |
| 21 | Low | The test run stopped at 300 s on MySQL: an export's `set_time_limit(300)` capped the whole suite | each test starts without a time limit |
| 22 | Low (MySQL only) | MySQL's JSON type reorders object keys: warehouse location parts (Zona / Rak / Tingkat) and used-return components lose their order | none needed on PostgreSQL (keeps the order) |

Test fixes (outdated tests, not code defects): XLSX layout, the retired PPB-RI workbook, the removed Goods Issue
module, Lend/Borrow return needing an estimate / document, analytics section names, optional recount reason, a
test reading this PC's live "off the internet" switch and share address, test data out of Firebird's INTEGER range.

## Known differences (accepted, Low)

- Equality with `=` minds upper / lower case and trailing spaces on PostgreSQL (MySQL `unicode_ci` / PAD SPACE did
  not). Handled where people type it (login, user uniqueness, searches, STPP choices); codes elsewhere are picked,
  not typed.
- Booleans come in the JSON as `true` / `false` instead of `1` / `0`; same meaning, the frontend never compares to
  1 / 0.
- ICU and MySQL's collation can order a few punctuation-only differences differently.

## Not changed on purpose

- Migration `2026_11_24_100000_stock_adjustment_documents` stays pending (it waits for its own approval).
- The MySQL database stays as it is: the rollback until PostgreSQL is accepted.
