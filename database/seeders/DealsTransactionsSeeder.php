<?php

namespace Database\Seeders;

/**
 * Seeds deals and transaction tables:
 * deal_ins, transaction_histories, survey_data, user_activities
 *
 * Run: php artisan db:seed --class=DealsTransactionsSeeder
 */
class DealsTransactionsSeeder extends SqlFileSeeder
{
    protected function sqlFile(): string
    {
        return '04_deals_transactions.sql';
    }
}
