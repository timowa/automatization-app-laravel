<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('agent_posting_channels')) {
            Schema::create('agent_posting_channels', function (Blueprint $table): void {
                $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
                $table->string('channel', 32);
                $table->boolean('enabled');
                $table->unique(['agent_id', 'channel']);
            });

        }
        if (! Schema::hasColumn('offers', 'posting_pending')) {
            Schema::table('offers', function (Blueprint $table): void {
                $table->unsignedBigInteger('posting_previous_offer_id')->nullable();
                $table->boolean('posting_pending')->default(false)->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropIndex(['posting_pending']);
            $table->dropColumn(['posting_pending', 'posting_previous_offer_id']);
        });
        Schema::dropIfExists('agent_posting_channels');
    }
};
