<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('channel_groups') && ! Schema::hasTable('vk_groups')) {
            Schema::table('channel_groups', function (Blueprint $table): void {
                $table->unique(['channel', 'group_id']);
            });

            return;
        }

        if (DB::table('vk_groups')->select('group_id')->groupBy('group_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Проверьте повторяющиеся ID групп в vk_groups перед переносом.');
        }

        Schema::rename('vk_groups', 'channel_groups');
        Schema::table('channel_groups', function (Blueprint $table): void {
            $table->bigInteger('group_id')->change();
            $table->string('channel', 32)->default('vk');
        });
        Schema::table('channel_groups', function (Blueprint $table): void {
            $table->unique(['channel', 'group_id']);
            $table->index(['channel', 'city']);
        });
    }

    public function down(): void
    {
        if (DB::table('migrations')->where('migration', '2026_12_11_000003_rename_vk_groups_to_channel_groups')->exists()) {
            Schema::table('channel_groups', function (Blueprint $table): void {
                $table->dropUnique(['channel', 'group_id']);
            });

            return;
        }

        if (DB::table('channel_groups')->where('channel', '!=', 'vk')->exists()) {
            throw new RuntimeException('Откат остановлен, чтобы сохранить группы других площадок.');
        }

        Schema::table('channel_groups', function (Blueprint $table): void {
            $table->dropUnique(['channel', 'group_id']);
            $table->dropIndex(['channel', 'city']);
            $table->dropColumn('channel');
            $table->integer('group_id')->change();
        });
        Schema::rename('channel_groups', 'vk_groups');
    }
};
