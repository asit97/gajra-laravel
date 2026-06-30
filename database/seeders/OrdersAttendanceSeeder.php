<?php

namespace Database\Seeders;

/**
 * Seeds orders and attendance tables:
 * orders, order_details, attendances, beat_schedules, expenses, expense_logs
 *
 * Run: php artisan db:seed --class=OrdersAttendanceSeeder
 */
class OrdersAttendanceSeeder extends SqlFileSeeder
{
    protected function sqlFile(): string
    {
        return '03_orders_attendance.sql';
    }
}
