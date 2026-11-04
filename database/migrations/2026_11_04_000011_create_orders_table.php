<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Native MySQL definitions retain the verified baseline precision and indexes.
        DB::unprepared(<<<'SQL'
CREATE TABLE `orders` (
`id` bigint unsigned NOT NULL AUTO_INCREMENT,
`order_number` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
`device_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
`table_number` int DEFAULT NULL,
`status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'awaiting_inventory',
`order_type` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'dine_in',
`total_amount` decimal(10,2) NOT NULL,
`payment_method` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
`created_at` timestamp NULL DEFAULT NULL,
`updated_at` timestamp NULL DEFAULT NULL,
`customer_name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
`customer_phone` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
`version` bigint unsigned NOT NULL DEFAULT '0',
PRIMARY KEY (`id`),
UNIQUE KEY `orders_order_number_unique` (`order_number`),
KEY `orders_created_at_index` (`created_at`),
KEY `orders_table_number_index` (`table_number`),
KEY `orders_status_index` (`status`),
KEY `orders_device_status_created_at_index` (`device_id`,`status`,`created_at`),
KEY `orders_status_created_at_index` (`status`,`created_at`),
KEY `orders_status_updated_at_index` (`status`,`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
