<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ok_accounts', function (Blueprint $table): void {
            $table->json('denied_actions')->nullable();
        });
        Schema::table('vk_loop_stories', function (Blueprint $table): void {
            $table->dateTime('last_attempt_at')->nullable();
            $table->dateTime('next_attempt_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vk_loop_stories', function (Blueprint $table): void {
            $table->dropColumn(['last_attempt_at', 'next_attempt_at']);
        });
        Schema::table('ok_accounts', function (Blueprint $table): void {
            $table->dropColumn('denied_actions');
        });
    }
};
