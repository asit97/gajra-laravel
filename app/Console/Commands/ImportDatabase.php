<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportDatabase extends Command
{
    protected $signature   = 'db:import {file : Full path to the SQL file}';
    protected $description = 'Import a SQL dump file into the current database';

    public function handle(): int
    {
        $file = $this->argument('file');

        if (! file_exists($file)) {
            $this->error("File not found: $file");
            return 1;
        }

        $size = round(filesize($file) / 1024 / 1024, 1);
        $this->info("Importing $file ({$size} MB) ...");

        // Split SQL file into individual statements and execute one by one
        // so we don't hit memory limits on large files
        $handle = fopen($file, 'r');
        if (! $handle) {
            $this->error("Cannot open file: $file");
            return 1;
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        $statement = '';
        $count     = 0;
        $bar       = null;

        while (($line = fgets($handle)) !== false) {
            // Skip comments and empty lines
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '/*')) {
                continue;
            }

            $statement .= $line;

            // Execute when we hit end of statement
            if (str_ends_with(rtrim($trimmed), ';')) {
                try {
                    DB::unprepared($statement);
                    $count++;

                    if ($count % 500 === 0) {
                        $this->line("  → $count statements executed...");
                    }
                } catch (\Exception $e) {
                    // Skip SET statements that MySQL doesn't support (from MariaDB dumps)
                    if (! str_contains($statement, 'sandbox mode') && ! str_contains($statement, 'NOTE_VERBOSITY')) {
                        $this->warn("  Skipped: " . substr($trimmed, 0, 80));
                    }
                }

                $statement = '';
            }
        }

        fclose($handle);

        DB::statement('SET FOREIGN_KEY_CHECKS=1');

        $this->info("Done! $count statements executed.");
        $this->info("Tables in database: " . count(DB::select('SHOW TABLES')));

        return 0;
    }
}
