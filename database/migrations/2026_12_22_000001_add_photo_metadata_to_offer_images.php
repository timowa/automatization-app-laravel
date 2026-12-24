<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offer_images', function (Blueprint $table): void {
            $table->text('type')->nullable();
            $table->unsignedBigInteger('vk_owner_id')->nullable();
            $table->unsignedBigInteger('vk_failed_task_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('offer_images', function (Blueprint $table): void {
            $table->dropColumn(['type', 'vk_owner_id', 'vk_failed_task_id']);
        });
    }
};
