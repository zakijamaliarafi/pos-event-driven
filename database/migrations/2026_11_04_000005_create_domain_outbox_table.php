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
CREATE TABLE `domain_outbox` (
`sequence` bigint unsigned NOT NULL AUTO_INCREMENT,
`id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
`event_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
`schema_version` smallint unsigned NOT NULL DEFAULT '1',
`aggregate_type` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
`aggregate_id` bigint unsigned NOT NULL,
`aggregate_version` bigint unsigned NOT NULL,
`correlation_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
`payload` json NOT NULL,
`occurred_at` timestamp NOT NULL,
`dispatched_at` timestamp NULL DEFAULT NULL,
`processed_at` timestamp NULL DEFAULT NULL,
`attempts` bigint unsigned NOT NULL DEFAULT '0',
`last_error` text COLLATE utf8mb4_unicode_ci,
PRIMARY KEY (`sequence`),
UNIQUE KEY `domain_outbox_aggregate_version_unique` (`aggregate_type`,`aggregate_id`,`aggregate_version`),
UNIQUE KEY `domain_outbox_id_unique` (`id`),
KEY `domain_outbox_processed_at_dispatched_at_index` (`processed_at`,`dispatched_at`),
`failed_cycles` int unsigned NOT NULL DEFAULT '0',
`active_delivery_id` char(36) DEFAULT NULL,
`next_attempt_at` timestamp NULL DEFAULT NULL,
`quarantined_at` timestamp NULL DEFAULT NULL,
`blocked_event_id` char(36) DEFAULT NULL,
`blocked_consumer` varchar(120) DEFAULT NULL,
`last_failed_at` timestamp NULL DEFAULT NULL,
`last_failed_consumer` varchar(120) DEFAULT NULL,
KEY `domain_outbox_recovery_index` (`processed_at`,`quarantined_at`,`next_attempt_at`,`dispatched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('domain_outbox');
    }
};
