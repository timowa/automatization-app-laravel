<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vk_video_settings', function (Blueprint $table): void {
            $table->boolean('upload_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('vk_video_settings', function (Blueprint $table): void {
            $table->dropColumn('upload_enabled');
        });
    }
};
