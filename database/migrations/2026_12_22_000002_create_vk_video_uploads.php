<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vk_video_uploads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('owner_id');
            $table->string('offer_code');
            $table->char('url_hash', 64);
            $table->text('source_url');
            $table->string('phase', 24);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('error_code', 48)->nullable();
            $table->string('file_key', 32)->nullable()->unique();
            $table->unsignedBigInteger('file_bytes')->nullable();
            $table->unsignedBigInteger('video_id')->nullable();
            $table->text('upload_url')->nullable();
            $table->timestamp('next_at')->nullable();
            $table->timestamp('queued_until')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->uuid('lease_token')->nullable();
            $table->timestamp('wait_until');
            $table->timestamp('confirm_until')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['agent_id', 'owner_id', 'offer_code', 'url_hash'], 'vk_video_identity');
            $table->index(['next_at', 'queued_until']);
        });

        Schema::create('vk_video_sources', function (Blueprint $table): void {
            $table->foreignId('upload_id')->constrained('vk_video_uploads')->cascadeOnDelete();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('publication_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('occurrence');
            $table->string('field', 40);
            $table->text('source_index')->nullable();
            $table->string('link_key', 16)->nullable();
            $table->text('title')->nullable();
            $table->primary(['offer_id', 'occurrence']);
        });

        Schema::create('vk_video_recipients', function (Blueprint $table): void {
            $table->foreignId('upload_id')->constrained('vk_video_uploads')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->timestamp('confirmed_at')->nullable();
            $table->primary(['upload_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vk_video_recipients');
        Schema::dropIfExists('vk_video_sources');
        Schema::dropIfExists('vk_video_uploads');
    }
};
