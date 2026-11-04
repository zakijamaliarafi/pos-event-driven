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
CREATE TABLE `order_read_models` (
`order_id` bigint unsigned NOT NULL,
`order_number` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
`status` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
`customer_name` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
`table_number` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
`total_amount` decimal(10,2) NOT NULL,
`paid_at` timestamp NULL DEFAULT NULL,
`version` bigint unsigned NOT NULL,
`created_at` timestamp NULL DEFAULT NULL,
`updated_at` timestamp NULL DEFAULT NULL,
PRIMARY KEY (`order_id`),
UNIQUE KEY `order_read_models_order_number_unique` (`order_number`),
KEY `order_read_models_status_updated_at_index` (`status`,`updated_at`),
KEY `order_read_models_paid_at_index` (`paid_at`),
CONSTRAINT `order_read_models_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_read_models');
    }
};
