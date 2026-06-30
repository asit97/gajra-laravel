<?php

namespace Database\Seeders;

/**
 * Seeds users, customers and related tables:
 * users, user_details, wallets, customers, customer_details, addresses,
 * beat_customers, beat_users, beats, tour_programmes, tour_details,
 * notes, media, redemptions, neft_redemption_details,
 * user_city_assigns, secondary_customers
 *
 * Run: php artisan db:seed --class=UsersCustomersSeeder
 */
class UsersCustomersSeeder extends SqlFileSeeder
{
    protected function sqlFile(): string
    {
        return '02_users_customers.sql';
    }
}
