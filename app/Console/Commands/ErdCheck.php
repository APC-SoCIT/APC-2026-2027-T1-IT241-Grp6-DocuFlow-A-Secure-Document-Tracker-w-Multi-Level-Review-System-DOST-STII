<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Lists every table of the database with its columns, types and
 * nullability, to compare with the ERD script
 * (docs/DocuFlow-ERD-V3-Script.sql).
 */
class ErdCheck extends Command
{
    protected $signature = 'docuflow:erd-check';

    protected $description = 'List every table with its columns, types and nullability, to compare with the ERD';

    // Laravel's own tables: not business data, so not in the ERD.
    private const LARAVEL_TABLES = ['cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs', 'migrations', 'sessions'];

    // Columns kept for email and password login until Sign in with Google.
    private const LOGIN_COLUMNS = ['users.password', 'users.remember_token'];

    public function handle(): int
    {
        $tables = collect(Schema::getTables(Schema::getCurrentSchemaName()))->pluck('name')->sort()->values();
        $erdTables = $tables->reject(fn (string $t) => in_array($t, self::LARAVEL_TABLES, true));

        foreach ($erdTables as $table) {
            $this->newLine();
            $this->line("<options=bold>{$table}</>");
            $this->table(['Column', 'Type', 'Null', 'Default', 'Note'], collect(Schema::getColumns($table))
                ->map(fn (array $c) => [
                    $c['name'],
                    $c['type'],
                    $c['nullable'] ? 'YES' : 'NO',
                    $c['default'] ?? '',
                    in_array("{$table}.{$c['name']}", self::LOGIN_COLUMNS, true) ? 'login only, not in the ERD' : '',
                ])
                ->all());
        }

        $this->newLine();
        $this->info("{$erdTables->count()} ERD tables, plus Laravel's own: ".$tables->intersect(self::LARAVEL_TABLES)->implode(', ').'.');

        return self::SUCCESS;
    }
}
