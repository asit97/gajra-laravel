<?php

namespace Database\Seeders;

/**
 * Seeds all reference/master tables:
 * departments, statuses, categories, subcategories, designations, roles,
 * customer_types, fields, brands, visit_types, states, expenses_types,
 * countries, permissions, role_has_permissions, master_distributors,
 * districts, product_details, products, beats, cities, pincodes, sales_targets
 *
 * Run: php artisan db:seed --class=ReferenceDataSeeder
 */
class ReferenceDataSeeder extends SqlFileSeeder
{
    protected function sqlFile(): string
    {
        return '01_reference_data.sql';
    }
}
