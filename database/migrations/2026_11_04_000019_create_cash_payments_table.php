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
CREATE TABLE `cash_payments` (
`id` bigint unsigned NOT NULL AUTO_INCREMENT,
`order_id` bigint unsigned NOT NULL,
`cashier_id` bigint unsigned NOT NULL,
`amount` decimal(10,2) NOT NULL,
`idempotency_key` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
`created_at` timestamp NULL DEFAULT NULL,
`updated_at` timestamp NULL DEFAULT NULL,
PRIMARY KEY (`id`),
UNIQUE KEY `cash_payments_order_id_unique` (`order_id`),
UNIQUE KEY `cash_payments_idempotency_key_unique` (`idempotency_key`),
KEY `cash_payments_cashier_id_foreign` (`cashier_id`),
CONSTRAINT `cash_payments_cashier_id_foreign` FOREIGN KEY (`cashier_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT,
CONSTRAINT `cash_payments_order_id_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_payments');
    }
};
