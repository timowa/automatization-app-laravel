<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_images', function (Blueprint $table): void {
            $table->boolean('vk_save_pending')->default(false);
        });

        Schema::table('vk_loop_stories', function (Blueprint $table): void {
            $table->unsignedBigInteger('banner_post_id')->nullable();
            $table->string('banner_path')->nullable();
            $table->unsignedBigInteger('stopped_by_task_id')->nullable()->index();
            $table->boolean('vk_save_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('vk_loop_stories', function (Blueprint $table): void {
            $table->dropIndex(['stopped_by_task_id']);
            $table->dropColumn(['banner_post_id', 'banner_path', 'stopped_by_task_id', 'vk_save_pending']);
        });

        Schema::table('offer_images', function (Blueprint $table): void {
            $table->dropColumn('vk_save_pending');
        });
    }
};
