<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->dropUnique('vk_video_agent_source');
            $table->unique(['agent_id', 'owner_id', 'url_hash', 'canonical'], 'vk_video_account_source');
        });
        Schema::create('ok_video_uploads', function (Blueprint $table): void {
            $table->string('profile_id', 32);
            $table->char('source_hash', 64);
            $table->string('video_id', 32)->nullable();
            $table->string('phase', 16);
            $table->timestamp('updated_at');
            $table->primary(['profile_id', 'source_hash']);
        });

        DB::table('publications as publication')->where('publication.channel', 'vk')
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('vk_video_sources as source')
                    ->join('vk_video_uploads as upload', 'upload.id', '=', 'source.upload_id')
                    ->whereColumn('source.publication_id', 'publication.id')
                    ->where(fn ($status) => $status->whereNotNull('upload.next_at')->orWhere('upload.phase', 'review'));
            })->select('publication.id', 'publication.metadata')->eachById(function (object $publication): void {
                DB::transaction(function () use ($publication): void {
                    $tasks = DB::table('publication_tasks')->where('publication_id', $publication->id);
                    $post = (clone $tasks)->where('type', 'vk_post')->value('id');
                    if ($post === null) {
                        return;
                    }
                    DB::table('publication_tasks')->insertOrIgnore([
                        'publication_id' => $publication->id,
                        'type' => 'vk_check_videos',
                        'action_key' => 'vk_check_videos',
                        'status' => 'waiting',
                        'dependent_task_id' => $post,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $metadata = json_decode($publication->metadata ?? '[]', true) ?? [];
                    $expected = $metadata['expected_actions'] ?? (clone $tasks)->whereNotNull('action_key')->pluck('action_key')->all();
                    $metadata['expected_actions'] = array_values(array_unique([...$expected, 'vk_check_videos']));
                    DB::table('publications')->where('id', $publication->id)->update(['metadata' => json_encode($metadata)]);
                });
            }, 100, 'publication.id', 'id');
    }

    public function down(): void
    {
        Schema::dropIfExists('ok_video_uploads');
        $duplicates = DB::table('vk_video_uploads')->where('canonical', true)->select('agent_id', 'url_hash')
            ->groupBy('agent_id', 'url_hash')->havingRaw('COUNT(*) > 1')->get();
        foreach ($duplicates as $identity) {
            $rows = DB::table('vk_video_uploads')->where((array) $identity)->where('canonical', true)->orderBy('id');
            $first = (clone $rows)->value('id');
            $rows->where('id', '!=', $first)->update(['canonical' => null]);
        }
        Schema::table('vk_video_uploads', function (Blueprint $table): void {
            $table->dropUnique('vk_video_account_source');
            $table->unique(['agent_id', 'url_hash', 'canonical'], 'vk_video_agent_source');
        });
    }
};
