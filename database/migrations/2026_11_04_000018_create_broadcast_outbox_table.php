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
CREATE TABLE `broadcast_outbox` (
`sequence` bigint unsigned NOT NULL AUTO_INCREMENT,
`id` char(36) NOT NULL,
`source_event_id` char(36) NOT NULL,
`message_key` varchar(191) NOT NULL,
`event_name` varchar(100) NOT NULL,
`broadcast_connection` varchar(50) NOT NULL,
`channels` json NOT NULL,
`payload` json NOT NULL,
`created_at` timestamp NOT NULL,
`dispatched_at` timestamp NULL DEFAULT NULL,
`sent_at` timestamp NULL DEFAULT NULL,
`attempts` int unsigned NOT NULL DEFAULT '0',
`last_error` text DEFAULT NULL,
PRIMARY KEY (`sequence`),
UNIQUE KEY `broadcast_outbox_id_unique` (`id`),
UNIQUE KEY `broadcast_outbox_message_unique` (`message_key`),
KEY `broadcast_outbox_pending_index` (`sent_at`,`dispatched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('broadcast_outbox');
    }
};
