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
CREATE TABLE `order_submissions` (
`idempotency_key` char(36) NOT NULL,
`request_fingerprint` char(64) NOT NULL,
`device_id` char(36) NOT NULL,
`order_id` bigint unsigned DEFAULT NULL,
`created_at` timestamp NOT NULL,
PRIMARY KEY (`idempotency_key`),
UNIQUE KEY `order_submissions_order_unique` (`order_id`),
CONSTRAINT `order_submissions_order_foreign` FOREIGN KEY (`order_id`) REFERENCES `orders` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('order_submissions');
    }
};
