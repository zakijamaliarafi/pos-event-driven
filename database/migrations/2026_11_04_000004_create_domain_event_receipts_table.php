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
CREATE TABLE `domain_event_receipts` (
`id` bigint unsigned NOT NULL AUTO_INCREMENT,
`event_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
`consumer` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
`processed_at` timestamp NOT NULL,
PRIMARY KEY (`id`),
UNIQUE KEY `domain_event_receipts_event_id_consumer_unique` (`event_id`,`consumer`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_event_receipts');
    }
};
