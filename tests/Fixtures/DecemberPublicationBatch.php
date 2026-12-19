<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Models\Agent;
use App\Models\Offer;
use App\Models\VkWallPost;
use App\Services\Posting\Recovery\DecemberCancellationPlan;
use Illuminate\Support\Facades\DB;

final class DecemberPublicationBatch
{
    public static function seed(?int $only = null): void
    {
        $plans = DecemberCancellationPlan::publications($only);
        $offers = [];
        foreach ($plans as $id => $plan) {
            $agent = $plan['agent'];
            if (! DB::table('agents')->where('id', $agent)->exists()) {
                Agent::factory()->create(['id' => $agent]);
            }
            $sn = $plan['offer'];
            $object = [10 => 6, 62 => 50, 193 => 172][$sn] ?? $sn;
            foreach (array_unique([$sn, $plan['latest']]) as $snapshot) {
                if (isset($offers[$snapshot])) {
                    continue;
                }
                $offers[$snapshot] = Offer::factory()->create([
                    'id' => $snapshot, 'offer_id' => $object, 'code' => 'example-'.$object, 'agent_id' => $agent,
                    'status' => in_array($snapshot, [62, 193], true) ? 3 : 1,
                    'skip_reason' => $snapshot === $plan['accepted'] || $snapshot === $sn ? null : 'Копия',
                ]);
            }
            $date = sprintf('2026-12-%02d 09:00:00', $plan['day']);
            DB::table('publications')->insert([
                'id' => $id, 'offer_id' => $sn, 'scenario' => $plan['scenario'], 'created_at' => $date, 'updated_at' => $date,
            ]);
            $types = $plan['scenario'] === 'rent_out'
                ? ['upload_images', 'post', 'repost', 'story', 'archive_product', 'end_loop_story']
                : ['upload_images', 'post', 'repost', 'loop_story', 'comment', $id === 5 ? 'edit_product' : 'create_product'];
            $post = $plan['ids'][1];
            $partial = in_array($id, [21, 25, 28, 29, 82, 97], true);
            foreach ($plan['ids'] as $i => $task) {
                $status = $partial
                    ? (in_array($task, [124, 148, 166, 172, 438, 440, 491], true) ? 'failed' : 'success')
                    : ($i === 0 || $task === 30 ? 'failed' : 'waiting');
                DB::table('publication_tasks')->insert([
                    'id' => $task, 'publication_id' => $id, 'type' => 'vk_'.$types[$i],
                    'dependent_task_id' => match ($types[$i]) {
                        'post' => $plan['ids'][0],
                        'upload_images', 'edit_product', 'archive_product', 'end_loop_story' => null,
                        default => $post,
                    },
                    'status' => $status, 'error' => $status === 'failed' ? 'private-error-'.$task : null,
                    'external_id' => $status === 'success' ? 'receipt-'.$task : null,
                    'created_at' => $date, 'updated_at' => $date,
                ]);
            }
            if ($partial) {
                VkWallPost::factory()->forOffer($sn)->forTask($post)->create();
            }
        }
    }
}
