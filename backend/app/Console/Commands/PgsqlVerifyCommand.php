<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Compares the MySQL source and the PostgreSQL copy (stockwise:pgsql-copy), table by table: row count, lowest /
 * highest id, and a fingerprint of every value of every row (booleans, numbers, dates and binary normalised so the
 * same value reads the same on both). Business totals (stock, ledger, money) are printed side by side as well.
 * Read only on both sides.
 */
class PgsqlVerifyCommand extends Command
{
    protected $signature = 'stockwise:pgsql-verify
        {--source=mysql}
        {--pg-host=127.0.0.1} {--pg-port=5432} {--pg-database=stockwise} {--pg-username=postgres} {--pg-password=}
        {--table=* : only these tables}';

    protected $description = 'Compare the MySQL database and its PostgreSQL copy row by row (counts, ids, value fingerprints, business totals)';

    /** sums that matter to the business, compared as exact decimals */
    private const TOTALS = [
        'inventory.actual_qty' => ['inventory', 'actual_qty'],
        'inventory.reserved_qty' => ['inventory', 'reserved_qty'],
        'stock_movements.qty' => ['stock_movements', 'qty'],
        'purchase_orders.total' => ['purchase_orders', 'total'],
        'purchase_order_items.line_total' => ['purchase_order_items', 'line_total'],
        'sales_orders.total' => ['sales_orders', 'total'],
        'item_unit_conversions.ratio' => ['item_unit_conversions', 'ratio'],
        'stock_opname_items.difference' => ['stock_opname_items', 'difference'],
    ];

    public function handle(): int
    {
        PgsqlCopyCommand::target($this->options());
        $src = DB::connection((string) $this->option('source'));
        $dst = DB::connection(PgsqlCopyCommand::TARGET);
        $only = (array) $this->option('table');
        $tables = collect($src->getSchemaBuilder()->getTableListing(schema: $src->getDatabaseName(), schemaQualified: false))
            ->when($only, fn ($c) => $c->intersect($only))->sort()->values();
        $pgTables = $dst->getSchemaBuilder()->getTableListing(schema: 'public', schemaQualified: false);
        $bad = 0;
        $rows = 0;
        foreach ($tables as $t) {
            if (! in_array($t, $pgTables, true)) {
                $this->error("  {$t}: missing in PostgreSQL");
                $bad++;

                continue;
            }
            [$a, $b] = [$this->fingerprint($src, $t), $this->fingerprint($dst, $t)];
            $rows += $a['count'];
            if ($a !== $b) {
                $bad++;
                $this->error(sprintf('  %-40s DIFFERENT  MySQL %s / PostgreSQL %s', $t, json_encode($a), json_encode($b)));
                $this->showDiff($src, $dst, $t);
            } else {
                $this->line(sprintf('  %-40s ok %10s rows', $t, number_format($a['count'])));
            }
        }
        $this->newLine();
        $this->info('Business totals (MySQL | PostgreSQL):');
        foreach (self::TOTALS as $label => [$t, $c]) {
            if (! $tables->contains($t) || ! $src->getSchemaBuilder()->hasColumn($t, $c)) {
                continue;
            }
            $x = $this->dec($src->table($t)->sum($c));
            $y = $this->dec($dst->table($t)->sum($c));
            $this->line(sprintf('  %-36s %24s | %-24s %s', $label, $x, $y, $x === $y ? 'ok' : 'DIFFERENT'));
            $bad += $x === $y ? 0 : 1;
        }
        $this->newLine();
        if ($bad) {
            $this->error("{$bad} differences.");

            return self::FAILURE;
        }
        $this->info(sprintf('%d tables, %s rows: identical.', $tables->count(), number_format($rows)));

        return self::SUCCESS;
    }

    /** @return array{count:int, min_id:?string, max_id:?string, hash:string} */
    private function fingerprint($conn, string $table): array
    {
        $cols = collect($conn->getSchemaBuilder()->getColumns($table))->keyBy('name');
        $names = $cols->keys()->sort()->values()->all(); // same column order on both sides
        // an integer id: streamed in id order; anything else (a uuid, no id): compared regardless of order
        $hasId = $cols->has('id') && preg_match('/int|serial/i', $cols['id']['type_name']) === 1;
        $q = $conn->table($table)->select($names);
        $hashes = [];
        $ordered = hash_init('sha1');
        $count = 0;
        $stream = $hasId ? $q->lazyById(5000, 'id') : $q->cursor();
        foreach ($stream as $r) {
            $line = [];
            foreach ($names as $c) {
                $line[] = $this->norm($r->{$c}, $cols[$c]['type_name']);
            }
            $h = sha1(implode("\x1f", $line));
            $count++;
            if ($hasId) {
                hash_update($ordered, $h);
            } else {
                $hashes[] = $h; // no id: compared regardless of order (collations sort text differently)
            }
        }
        if (! $hasId) {
            sort($hashes);
            hash_update($ordered, implode('', $hashes));
        }
        $ids = $hasId ? $conn->table($table)->selectRaw('MIN(id) a, MAX(id) b')->first() : null;

        return ['count' => $count, 'min_id' => $ids?->a !== null ? (string) $ids->a : null, 'max_id' => $ids?->b !== null ? (string) $ids->b : null, 'hash' => hash_final($ordered)];
    }

    /** The first rows that differ (by id), column by column. */
    private function showDiff($src, $dst, string $table): void
    {
        $cols = collect($src->getSchemaBuilder()->getColumns($table))->keyBy('name');
        if (! $cols->has('id') || $src->table($table)->count() > 200000) {
            return;
        }
        $read = fn ($c) => $c->table($table)->orderBy('id')->get()->keyBy(fn ($r) => (string) $r->id);
        [$a, $b] = [$read($src), $read($dst)];
        $shown = 0;
        foreach ($a as $id => $r) {
            $o = $b->get($id);
            foreach ($cols as $name => $col) {
                $x = $this->norm($r->{$name}, $col['type_name']);
                $y = $o ? $this->norm($o->{$name} ?? null, $col['type_name']) : '(no row)';
                if ($x !== $y) {
                    $this->line("      id {$id} {$name}: MySQL ".json_encode($x).' | PostgreSQL '.json_encode($y));
                    if (++$shown >= 8) {
                        return;
                    }
                }
            }
        }
    }

    /** One value as text, the same on MySQL and PostgreSQL. */
    private function norm(mixed $v, string $type): string
    {
        if ($v === null) {
            return "\x00NULL";
        }
        if (is_resource($v)) {
            $v = stream_get_contents($v);
        }
        $type = strtolower($type);
        // a real boolean (PostgreSQL); MySQL's tinyint is compared as the number it holds (0 / 1 for a boolean)
        if (str_starts_with($type, 'bool')) {
            return in_array(strtolower((string) $v), ['1', 't', 'true'], true) ? '1' : '0';
        }
        if (in_array($type, ['bytea', 'blob', 'longblob', 'mediumblob', 'binary', 'varbinary'], true)) {
            $s = (string) $v;

            return str_starts_with($s, '\\x') ? substr($s, 2) : bin2hex($s);
        }
        if (in_array($type, ['decimal', 'numeric', 'int', 'integer', 'bigint', 'smallint', 'mediumint', 'tinyint', 'int2', 'int4', 'int8', 'serial', 'bigserial'], true)) {
            return $this->dec($v);
        }
        if (in_array($type, ['double', 'float', 'real', 'float4', 'float8', 'double precision'], true)) {
            return (string) (float) $v;
        }
        if (str_starts_with($type, 'timestamp') || $type === 'datetime') {
            return substr((string) $v, 0, 19);
        }
        if ($type === 'json' || $type === 'jsonb') {
            $d = json_decode((string) $v, true);

            return $d === null && trim((string) $v) !== 'null' ? (string) $v : json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $v;
    }

    /** A number as an exact decimal without trailing zeros: 12.5000 and 12.5 read the same. */
    private function dec(mixed $v): string
    {
        $s = trim((string) ($v ?? '0'));
        if (str_contains($s, '.')) {
            $s = rtrim(rtrim($s, '0'), '.');
        }

        return $s === '' || $s === '-0' ? '0' : $s;
    }
}
