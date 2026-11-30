<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * Moves STOCKWISE from MySQL to PostgreSQL in one go, with the PG_* lines of .env:
 *   1. copies MySQL into the PostgreSQL database (stockwise:pgsql-copy --fresh: only that database is written)
 *   2. compares both row by row (stockwise:pgsql-verify)
 *   3. only when they are identical: .env switched to PostgreSQL, the MySQL lines kept as MYSQL_* (rollback)
 * Refuses when the app already runs on PostgreSQL (the copy would empty the live database).
 *
 *   php artisan stockwise:switch-to-pgsql            (run by switch-to-postgres.bat)
 *   php artisan stockwise:switch-to-pgsql --rollback (back to MySQL)
 */
class PgsqlSwitchCommand extends Command
{
    protected $signature = 'stockwise:switch-to-pgsql {--rollback : put .env back on MySQL}';

    protected $description = 'Copy + verify MySQL into PostgreSQL (PG_* in .env), then switch the app to PostgreSQL';

    public function handle(): int
    {
        $path = base_path('.env');
        $env = file_get_contents($path);
        if ($this->option('rollback')) {
            return $this->rollback($path, $env);
        }
        if (config('database.default') === 'pgsql') {
            $this->error('STOCKWISE sudah berjalan di PostgreSQL. Tidak ada yang disalin (menyalin lagi akan mengosongkan database live).');

            return self::FAILURE;
        }
        $pg = ['pg-host' => env('PG_HOST', '127.0.0.1'), 'pg-port' => env('PG_PORT', '5432'), 'pg-database' => env('PG_DATABASE', 'stockwise'),
            'pg-username' => (string) env('PG_USERNAME', ''), 'pg-password' => (string) env('PG_PASSWORD', '')];
        if ($pg['pg-username'] === '') {
            $this->error('Isi PG_USERNAME dan PG_PASSWORD di backend\\.env dulu.');

            return self::FAILURE;
        }

        $this->info('1/3 Menyalin MySQL ke PostgreSQL …');
        try {
            $copy = Artisan::call('stockwise:pgsql-copy', ['--fresh' => true] + collect($pg)->mapWithKeys(fn ($v, $k) => ["--{$k}" => $v])->all(), $this->output);
        } catch (\Throwable $e) {
            $this->error('Penyalinan gagal: '.$e->getMessage());
            if (str_contains($e->getMessage(), 'session_replication_role')) {
                $this->warn('User PostgreSQL perlu hak SUPERUSER selama penyalinan: ALTER ROLE '.$pg['pg-username'].' SUPERUSER;');
            }

            return self::FAILURE;
        }
        if ($copy !== self::SUCCESS) {
            $this->error('Penyalinan tidak selesai. Aplikasi tetap di MySQL.');

            return self::FAILURE;
        }

        $this->info('2/3 Memeriksa salinan baris per baris …');
        ini_set('memory_limit', '3G');
        $verify = Artisan::call('stockwise:pgsql-verify', collect($pg)->mapWithKeys(fn ($v, $k) => ["--{$k}" => $v])->all(), $this->output);
        if ($verify !== self::SUCCESS) {
            $this->error('Salinan berbeda dari MySQL. Aplikasi tetap di MySQL.');

            return self::FAILURE;
        }

        $this->info('3/3 Memindahkan aplikasi ke PostgreSQL …');
        $old = [];
        foreach (['DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD'] as $k) {
            $old[$k] = $this->value($env, $k);
        }
        $new = ['DB_CONNECTION' => 'pgsql', 'DB_HOST' => $pg['pg-host'], 'DB_PORT' => $pg['pg-port'], 'DB_DATABASE' => $pg['pg-database'],
            'DB_USERNAME' => $pg['pg-username'], 'DB_PASSWORD' => $pg['pg-password']];
        copy($path, $path.'.before-pgsql');
        foreach ($new as $k => $v) {
            $env = $this->set($env, $k, $v);
        }
        foreach ($old as $k => $v) {
            $env = $this->set($env, 'MYSQL_'.substr($k, 3), (string) $v); // MYSQL_CONNECTION, MYSQL_HOST … for the rollback
        }
        file_put_contents($path, $env);
        Artisan::call('config:clear');
        $this->info('Selesai: STOCKWISE sekarang memakai PostgreSQL. Restart server (start-server.bat) lalu buka STOCKWISE seperti biasa.');
        $this->line('Kembali ke MySQL kapan saja: php artisan stockwise:switch-to-pgsql --rollback  (salinan .env lama: .env.before-pgsql)');

        return self::SUCCESS;
    }

    private function rollback(string $path, string $env): int
    {
        if ($this->value($env, 'MYSQL_CONNECTION') === null) {
            $this->error('Tidak ada baris MYSQL_ di .env: aplikasi belum pernah dipindahkan.');

            return self::FAILURE;
        }
        foreach (['CONNECTION', 'HOST', 'PORT', 'DATABASE', 'USERNAME', 'PASSWORD'] as $k) {
            $env = $this->set($env, "DB_{$k}", (string) $this->value($env, "MYSQL_{$k}"));
        }
        file_put_contents($path, $env);
        Artisan::call('config:clear');
        $this->info('STOCKWISE kembali ke MySQL. Restart server. (Yang diinput selama di PostgreSQL tidak ada di MySQL.)');

        return self::SUCCESS;
    }

    private function value(string $env, string $key): ?string
    {
        return preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $env, $m) ? trim($m[1], "\r") : null;
    }

    private function set(string $env, string $key, string $value): string
    {
        $value = preg_match('/[\s#"]/', $value) ? '"'.str_replace('"', '\"', $value).'"' : $value;
        $line = "{$key}={$value}";
        if (preg_match('/^'.preg_quote($key, '/').'=.*$/m', $env)) {
            return preg_replace('/^'.preg_quote($key, '/').'=.*$/m', str_replace(['\\', '$'], ['\\\\', '\$'], $line), $env, 1);
        }

        return rtrim($env)."\n{$line}\n";
    }
}
