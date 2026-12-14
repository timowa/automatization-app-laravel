<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::rename('vk_groups', 'channel_groups');
        Schema::table('channel_groups', function (Blueprint $table) {
            $table->bigInteger('group_id')->change();
            $table->string('channel', 32)->default('vk');
            $table->index(['channel', 'city']);
        });
    }

    public function down(): void
    {
        if (DB::table('channel_groups')->where('channel', '!=', 'vk')
            ->orWhereNotBetween('group_id', [-2147483648, 2147483647])->exists()) {
            throw new RuntimeException('The old group table cannot represent all current groups.');
        }

        Schema::table('channel_groups', function (Blueprint $table) {
            $table->dropIndex(['channel', 'city']);
            $table->dropColumn('channel');
            $table->integer('group_id')->change();
        });
        Schema::rename('channel_groups', 'vk_groups');
    }
};
