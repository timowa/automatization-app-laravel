<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table): void {
            $table->string('channel', 32)->default('vk');
            $table->string('state', 32)->default('tasks');
            $table->string('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->string('scenario')->nullable()->change();
            $table->unique(['offer_id', 'channel']);
        });
        Schema::table('publication_tasks', function (Blueprint $table): void {
            $table->string('action_key')->nullable();
            $table->string('operation', 32)->nullable();
            $table->string('destination')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->json('result')->nullable();
            $table->unique(['publication_id', 'action_key']);
        });
    }

    public function down(): void
    {
        Schema::table('publication_tasks', function (Blueprint $table): void {
            $table->dropUnique(['publication_id', 'action_key']);
            $table->dropColumn(['action_key', 'operation', 'destination', 'idempotency_key', 'result']);
        });
        Schema::table('publications', function (Blueprint $table): void {
            $table->dropUnique(['offer_id', 'channel']);
            $table->dropColumn(['channel', 'state', 'reason', 'metadata']);
        });
    }
};
