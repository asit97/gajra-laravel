<?php

namespace Database\Seeders;

/**
 * Seeds visit reports and check-in tables (largest dataset):
 * notifications, check_in, visit_reports, visit_report_enrichments
 *
 * Run: php artisan db:seed --class=VisitsCheckInsSeeder
 */
class VisitsCheckInsSeeder extends SqlFileSeeder
{
    protected function sqlFile(): string
    {
        return '05_visits_checkins.sql';
    }
}
