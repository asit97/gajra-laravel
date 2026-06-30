<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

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

        // Increase memory and time limits for large files
        ini_set('memory_limit', '512M');
        set_time_limit(0);

        $pdo = DB::connection()->getPdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $pdo->exec('SET AUTOCOMMIT=0');

        $handle = fopen($path, 'r');
        $statement = '';
        $count     = 0;
        $errors    = 0;

        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);

            // Skip blank lines, comments, and MariaDB-specific directives
            if ($trimmed === ''
                || str_starts_with($trimmed, '--')
                || str_starts_with($trimmed, '/*')
                || str_starts_with($trimmed, '/*!')
            ) {
                continue;
            }

            // Skip LOCK/UNLOCK/SET lines that PDO doesn't need
            if (preg_match('/^(LOCK TABLES|UNLOCK TABLES|SET @|SET @@AUTOCOMMIT)/i', $trimmed)) {
                continue;
            }

            $statement .= $line;

            // Execute when we reach the end of a statement
            if (str_ends_with(rtrim($trimmed), ';')) {
                try {
                    $pdo->exec($statement);
                    $count++;

                    // Commit every 500 statements to avoid huge transactions
                    if ($count % 500 === 0) {
                        $pdo->exec('COMMIT');
                        $this->command->line("    → {$count} statements...");
                    }
                } catch (\Exception $e) {
                    $errors++;
                    if ($errors <= 5) {
                        $this->command->warn("  Skipped: " . substr($trimmed, 0, 100));
                    }
                }

                $statement = '';
            }
        }

        fclose($handle);

        $pdo->exec('COMMIT');
        $pdo->exec('SET AUTOCOMMIT=1');
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');

        $this->command->info("  ✓ {$this->sqlFile()} — {$count} statements done" . ($errors ? ", {$errors} skipped" : "") . ".");
    }
}
