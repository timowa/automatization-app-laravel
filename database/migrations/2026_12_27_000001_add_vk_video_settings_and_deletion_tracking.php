<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vk_video_settings', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->boolean('attach_to_post');
            $table->boolean('delete_on_archive');
        });

        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->dropUnique('vk_video_identity');
            $table->timestamp('deleted_at')->nullable();
            $table->index('offer_code');
        });
    }

    public function down(): void
    {
        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->dropIndex(['offer_code']);
            $table->dropColumn('deleted_at');
        });
        Schema::dropIfExists('vk_video_settings');
        // The canonical index continues to enforce uniqueness after historical uploads have accumulated.
    }
};
