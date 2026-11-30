<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Copies the STOCKWISE MySQL database into an empty PostgreSQL database, repeatably:
 *
 *   1. schema  the PostgreSQL schema is made by the migrations that RAN on MySQL (a migration still pending on MySQL
 *              stays pending), so both have the same tables and columns
 *   2. data    every table, in chunks; booleans (MySQL tinyint) and binary columns converted, generated columns left
 *              to PostgreSQL; foreign keys are not checked while copying (rows come in any order) and are checked
 *              afterwards, every one of them
 *   3. ids     every id sequence set past the highest id, so new rows never collide
 *
 * MySQL is only read. The target must be empty unless --fresh is given (then all its tables are emptied first).
 * Check the result with stockwise:pgsql-verify.
 *
 *   php artisan stockwise:pgsql-copy --pg-database=stockwise --pg-username=stockwise --pg-password=…
 */
class PgsqlCopyCommand extends Command
{
    protected $signature = 'stockwise:pgsql-copy
        {--source=mysql : the MySQL connection to read}
        {--pg-host=127.0.0.1} {--pg-port=5432} {--pg-database=stockwise} {--pg-username=postgres} {--pg-password=}
        {--fresh : empty the target first (only the target is ever written)}
        {--skip-schema : the target schema already exists}
        {--chunk=2000 : rows read at a time}';

    protected $description = 'Copy the STOCKWISE MySQL database into PostgreSQL (schema from the ran migrations, data, sequences, FK check)';

    public const TARGET = 'pgsql_copy_target';

    public function handle(): int
    {
        $source = (string) $this->option('source');
        self::target($this->options());
        $src = DB::connection($source);
        $dst = DB::connection(self::TARGET);
        if ($src->getDriverName() !== 'mysql' || $dst->getDriverName() !== 'pgsql') {
            $this->error('The source must be a MySQL connection and the target PostgreSQL.');

            return self::FAILURE;
        }
        $this->info("Source: MySQL {$src->getDatabaseName()} · Target: PostgreSQL {$dst->getDatabaseName()} @ {$this->option('pg-host')}:{$this->option('pg-port')}");

        $existing = $this->tables($dst);
        if ($existing && ! $this->option('fresh') && ! $this->option('skip-schema')) {
            $this->error('The target database is not empty. Use --fresh to empty it (only the target), or --skip-schema.');

            return self::FAILURE;
        }
        if ($this->option('fresh') && $existing) {
            $this->warn('Emptying the target: dropping its tables…');
            $dst->statement('DROP SCHEMA public CASCADE');
            $dst->statement('CREATE SCHEMA public');
        }

        if (! $this->option('skip-schema')) {
            $this->schema($src);
        }

        $tables = $this->tables($src);
        // tables no migration makes (the accurate_* mirrors the removed sync agent created): built from MySQL's definition
        foreach (array_diff($tables, $this->tables($dst)) as $t) {
            if (! str_starts_with($t, 'accurate_')) {
                continue;
            }
            $this->createLike($src, $dst, $t);
            $this->line("  {$t}: made from its MySQL definition (no migration makes it)");
        }
        $missing = array_diff($tables, $this->tables($dst));
        if ($missing) {
            $this->error('Tables of MySQL missing in PostgreSQL: '.implode(', ', $missing));

            return self::FAILURE;
        }

        $started = microtime(true);
        // the migrations put some rows in (permissions, settings): MySQL's rows replace them. Emptied all at once,
        // before anything is copied (a TRUNCATE … CASCADE of one table would empty the tables pointing at it)
        $dst->statement('TRUNCATE '.collect($tables)->map(fn ($t) => '"'.$t.'"')->implode(', ').' RESTART IDENTITY CASCADE');
        $dst->statement('SET session_replication_role = replica'); // FKs and triggers off while copying (checked afterwards)
        try {
            foreach ($tables as $t) {
                $n = $this->copyTable($src, $dst, $t);
                $this->line(sprintf('  %-40s %10s rows', $t, number_format($n)));
            }
        } finally {
            $dst->statement('SET session_replication_role = DEFAULT');
        }
        $this->sequences($dst, $tables);
        $broken = $this->checkForeignKeys($dst, $tables);
        $this->info(sprintf('Copied %d tables in %.1f s.', count($tables), microtime(true) - $started));
        if ($broken) {
            $this->error('Foreign keys pointing at nothing (also true on MySQL if listed there):');
            foreach ($broken as $b) {
                $this->line("  {$b}");
            }

            return self::FAILURE;
        }
        $this->info('All foreign keys hold.');

        return self::SUCCESS;
    }

    /** The target connection, from the options (never the app's own connection). */
    public static function target(array $o): void
    {
        Config::set('database.connections.'.self::TARGET, [
            'driver' => 'pgsql', 'host' => $o['pg-host'], 'port' => $o['pg-port'], 'database' => $o['pg-database'],
            'username' => $o['pg-username'], 'password' => (string) ($o['pg-password'] ?? ''), 'charset' => 'utf8', 'prefix' => '',
            'prefix_indexes' => true, 'search_path' => 'public', 'sslmode' => 'prefer',
        ]);
        DB::purge(self::TARGET);
    }

    /** @return list<string> */
    private function tables($conn): array
    {
        // the tables of this database only (MySQL: its own schema; PostgreSQL: public), migrations included
        $schema = $conn->getDriverName() === 'pgsql' ? 'public' : $conn->getDatabaseName();

        return collect($conn->getSchemaBuilder()->getTableListing(schema: $schema, schemaQualified: false))->sort()->values()->all();
    }

    /** A table as MySQL defines it: same column names (upper case kept, quoted), types, nullability and primary key. */
    private function createLike($src, $dst, string $table): void
    {
        $db = $src->getDatabaseName();
        $cols = $src->select('SELECT column_name AS c, data_type AS t, character_maximum_length AS len, numeric_precision AS p, numeric_scale AS s, is_nullable AS n
            FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position', [$db, $table]);
        $pk = collect($src->select("SELECT column_name AS c FROM information_schema.statistics WHERE table_schema = ? AND table_name = ? AND index_name = 'PRIMARY' ORDER BY seq_in_index", [$db, $table]))->pluck('c');
        $defs = [];
        foreach ($cols as $c) {
            $type = match (strtolower($c->t)) {
                'varchar' => 'VARCHAR('.(int) $c->len.')',
                'char' => 'CHAR('.(int) $c->len.')',
                'text', 'mediumtext', 'longtext', 'tinytext' => 'TEXT',
                'int', 'mediumint' => 'INTEGER',
                'bigint' => 'BIGINT',
                'smallint', 'tinyint' => 'SMALLINT',
                'decimal' => 'NUMERIC('.(int) $c->p.','.(int) $c->s.')',
                'double' => 'DOUBLE PRECISION',
                'float' => 'REAL',
                'date' => 'DATE',
                'datetime', 'timestamp' => 'TIMESTAMP(0) WITHOUT TIME ZONE',
                'time' => 'TIME(0) WITHOUT TIME ZONE',
                'blob', 'longblob', 'mediumblob', 'tinyblob', 'binary', 'varbinary' => 'BYTEA',
                'json' => 'JSON',
                default => throw new \RuntimeException("{$table}.{$c->c}: MySQL type {$c->t} has no mapping"),
            };
            $defs[] = '"'.$c->c.'" '.$type.($c->n === 'NO' ? ' NOT NULL' : '');
        }
        if ($pk->isNotEmpty()) {
            $defs[] = 'PRIMARY KEY ('.$pk->map(fn ($c) => '"'.$c.'"')->implode(', ').')';
        }
        $dst->statement('CREATE TABLE "'.$table.'" ('.implode(', ', $defs).')');
    }

    /** The schema made by exactly the migrations that ran on MySQL, in their order. */
    private function schema($src): void
    {
        $ran = $src->table('migrations')->orderBy('id')->pluck('migration')->all();
        $dir = database_path('migrations');
        $paths = [];
        foreach ($ran as $m) {
            $file = "{$dir}/{$m}.php";
            if (! is_file($file)) {
                throw new \RuntimeException("Migration {$m} ran on MySQL but its file is missing.");
            }
            $paths[] = $file;
        }
        $pending = array_diff(array_map(fn ($f) => basename($f, '.php'), glob("{$dir}/*.php")), $ran);
        $this->info('Schema: '.count($paths).' migrations that ran on MySQL'.($pending ? ' (left pending, as on MySQL: '.implode(', ', $pending).')' : ''));
        $code = Artisan::call('migrate', ['--database' => self::TARGET, '--path' => $paths, '--realpath' => true, '--force' => true]);
        if ($code !== 0) {
            throw new \RuntimeException('Migrating the target failed: '.Artisan::output());
        }
    }

    private function copyTable($src, $dst, string $table): int
    {
        $srcCols = collect($src->getSchemaBuilder()->getColumns($table))->keyBy('name');
        $dstCols = collect($dst->getSchemaBuilder()->getColumns($table))->keyBy('name');
        $generated = collect($dst->select('SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND is_generated = ?', [$table, 'ALWAYS']))
            ->pluck('column_name')->all();
        $onlySrc = $srcCols->keys()->diff($dstCols->keys())->all();
        $onlyDst = $dstCols->keys()->diff($srcCols->keys())->all();
        if ($onlySrc || $onlyDst) {
            throw new \RuntimeException("{$table}: columns differ (MySQL only: ".implode(',', $onlySrc).'; PostgreSQL only: '.implode(',', $onlyDst).')');
        }
        $cols = $srcCols->keys()->reject(fn ($c) => in_array($c, $generated, true) || ($srcCols[$c]['generation'] ?? null) !== null)->values()->all();
        $bool = $dstCols->filter(fn ($c) => str_starts_with($c['type_name'], 'bool'))->keys()->all();
        $bytea = $dstCols->filter(fn ($c) => $c['type_name'] === 'bytea')->keys()->all();
        $batch = max(1, min((int) $this->option('chunk'), intdiv(60000, max(1, count($cols)))));
        $q = $src->table($table)->select($cols);
        $rows = $srcCols->has('id') ? $q->lazyById((int) $this->option('chunk'), 'id') : $q->orderBy($cols[0])->lazy((int) $this->option('chunk'));
        $n = 0;
        $buffer = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            foreach ($bool as $c) {
                if ($r[$c] !== null) {
                    $r[$c] = (bool) (int) $r[$c];
                }
            }
            foreach ($bytea as $c) {
                if ($r[$c] !== null) {
                    $r[$c] = '\\x'.bin2hex((string) $r[$c]); // bytea in hex, so no byte is read as text
                }
            }
            $buffer[] = $r;
            if (count($buffer) >= $batch) {
                $dst->table($table)->insert($buffer);
                $n += count($buffer);
                $buffer = [];
            }
        }
        if ($buffer) {
            $dst->table($table)->insert($buffer);
            $n += count($buffer);
        }

        return $n;
    }

    /** Every id sequence past the highest id copied. */
    private function sequences($dst, array $tables): void
    {
        foreach ($tables as $t) {
            foreach ($dst->select("SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_default LIKE 'nextval(%'", [$t]) as $c) {
                $col = $c->column_name;
                $dst->select('SELECT setval(pg_get_serial_sequence(?, ?), COALESCE((SELECT MAX("'.$col.'") FROM "'.$t.'"), 1), (SELECT MAX("'.$col.'") FROM "'.$t.'") IS NOT NULL)', [$t, $col]);
            }
        }
    }

    /** @return list<string> every foreign key with rows pointing at nothing */
    private function checkForeignKeys($dst, array $tables): array
    {
        $broken = [];
        foreach ($tables as $t) {
            foreach ($dst->getSchemaBuilder()->getForeignKeys($t) as $fk) {
                $on = collect($fk['columns'])->map(fn ($c, $i) => "p.\"{$fk['foreign_columns'][$i]}\" = c.\"{$c}\"")->implode(' AND ');
                $notNull = collect($fk['columns'])->map(fn ($c) => "c.\"{$c}\" IS NOT NULL")->implode(' AND ');
                $n = (int) $dst->selectOne("SELECT COUNT(*) n FROM \"{$t}\" c WHERE {$notNull} AND NOT EXISTS (SELECT 1 FROM \"{$fk['foreign_table']}\" p WHERE {$on})")->n;
                if ($n > 0) {
                    $broken[] = "{$t}.".implode(',', $fk['columns'])." → {$fk['foreign_table']}: {$n} rows";
                }
            }
        }

        return $broken;
    }
}
