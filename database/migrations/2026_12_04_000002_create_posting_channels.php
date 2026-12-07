<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_posting_channels', function (Blueprint $table): void {
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32);
            $table->boolean('enabled');
            $table->unique(['agent_id', 'channel']);
        });

        Schema::create('offer_channel_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32);
            $table->foreignId('publication_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('scenario')->nullable();
            $table->string('state', 32)->index();
            $table->string('reason')->nullable();
            $table->json('plan')->nullable();
            $table->json('results')->nullable();
            $table->timestamp('enqueued_at')->nullable();
            $table->timestamps();
            $table->unique(['offer_id', 'channel']);
        });

        Schema::table('offers', function (Blueprint $table): void {
            $table->unsignedBigInteger('posting_previous_offer_id')->nullable();
            $table->boolean('posting_pending')->default(false)->index();
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropIndex(['posting_pending']);
            $table->dropColumn(['posting_pending', 'posting_previous_offer_id']);
        });
        Schema::dropIfExists('offer_channel_runs');
        Schema::dropIfExists('agent_posting_channels');
    }
};
