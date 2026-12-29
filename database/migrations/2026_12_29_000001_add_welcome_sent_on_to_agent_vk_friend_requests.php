<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_vk_friend_requests', function (Blueprint $table) {
            $table->date('welcome_sent_on')->nullable()->index();
        });

        // Previously, successful delivery was the final update. ID 1 means an existing conversation.
        DB::table('agent_vk_friend_requests')->where('message_id', '>', 1)
            ->whereNull('welcome_sent_on')
            ->update(['welcome_sent_on' => DB::raw('DATE(updated_at)')]);
    }

    public function down(): void
    {
        Schema::table('agent_vk_friend_requests', function (Blueprint $table) {
            $table->dropIndex(['welcome_sent_on']);
            $table->dropColumn('welcome_sent_on');
        });
    }
};
