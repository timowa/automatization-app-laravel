<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->boolean('canonical')->nullable()->default(true);
        });

        $duplicates = DB::table('vk_video_uploads')->select('agent_id', 'url_hash')
            ->groupBy('agent_id', 'url_hash')->havingRaw('COUNT(*) > 1')->get();
        foreach ($duplicates as $identity) {
            DB::transaction(function () use ($identity): void {
                $rows = DB::table('vk_video_uploads')->where((array) $identity)
                    ->orderByRaw('CASE WHEN confirmed_at IS NOT NULL THEN 0
                        WHEN video_id IS NOT NULL OR phase IN (?, ?) THEN 1 ELSE 2 END', ['reserving', 'review'])
                    ->orderBy('id')->lockForUpdate()->get();
                $primary = $rows->shift();
                foreach ($rows as $duplicate) {
                    DB::table('vk_video_sources')->where('upload_id', $duplicate->id)->update(['upload_id' => $primary->id]);
                    DB::table('vk_video_uploads')->where('id', $duplicate->id)->update([
                        'canonical' => null,
                        'phase' => $duplicate->confirmed_at === null ? 'review' : $duplicate->phase,
                        'next_at' => $duplicate->confirmed_at === null ? null : $duplicate->next_at,
                        'upload_url' => null,
                    ]);
                }
            });
        }

        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->unique(['agent_id', 'url_hash', 'canonical'], 'vk_video_agent_source');
        });

        Schema::create('vk_post_videos', function (Blueprint $table): void {
            $table->foreignId('publication_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('upload_id')->nullable()->constrained('vk_video_uploads')->nullOnDelete();
            $table->timestamp('next_at')->nullable()->index();
            $table->timestamp('attached_at')->nullable();
            $table->string('error_code', 48)->nullable();
        });

        DB::table('vk_post_videos')->insertUsing(['publication_id', 'next_at'],
            DB::table('vk_video_sources')->select('publication_id')->selectRaw('? as next_at', [now()])->distinct());
    }

    public function down(): void
    {
        Schema::dropIfExists('vk_post_videos');
        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->dropUnique('vk_video_agent_source');
            $table->dropColumn('canonical');
        });
    }
};
