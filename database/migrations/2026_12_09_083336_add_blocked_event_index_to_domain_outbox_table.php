<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('domain_outbox', function (Blueprint $table): void {
            $table->index(['blocked_event_id', 'blocked_consumer'], 'domain_outbox_blocked_event_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('domain_outbox', function (Blueprint $table): void {
            $table->dropIndex('domain_outbox_blocked_event_index');
        });
    }
};
