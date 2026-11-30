<?php

namespace App\Support\Database;

use Illuminate\Database\PostgresConnection as BasePostgresConnection;

/** The pgsql connection of STOCKWISE: Laravel's, with `like` as case-insensitive as it was on MySQL. */
class PostgresConnection extends BasePostgresConnection
{
    protected function getDefaultQueryGrammar()
    {
        return new CaseInsensitivePostgresGrammar($this);
    }
}
