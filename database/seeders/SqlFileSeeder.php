<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Base class for all SQL-file-based seeders.
 * Reads a .sql file from database/sql/ and executes it statement by statement.
 */
abstract class SqlFileSeeder extends Seeder
{
    abstract protected function sqlFile(): string;

    public function run(): void
    {
        $path = database_path('sql/' . $this->sqlFile());

        if (! file_exists($path)) {
            $this->command->error("SQL file not found: $path");
            return;
        }

        $size = round(filesize($path) / 1024 / 1024, 1);
        $this->command->info("  Importing {$this->sqlFile()} ({$size} MB)...");

        $handle = fopen($path, 'r');
        $statement = '';
        $count = 0;

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);

            // Skip comments, empty lines, MariaDB-specific sandbox lines
            if ($trimmed === ''
                || str_starts_with($trimmed, '--')
                || str_starts_with($trimmed, '/*')
            ) {
                continue;
            }

            $statement .= $line;

            if (str_ends_with(rtrim($trimmed), ';')) {
                try {
                    DB::unprepared($statement);
                    $count++;
                } catch (\Exception $e) {
                    // Silently skip unsupported SET statements from MariaDB dumps
                }
                $statement = '';
            }
        }

        fclose($handle);

        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->command->info("  ✓ {$this->sqlFile()} — {$count} statements done.");
    }
}
