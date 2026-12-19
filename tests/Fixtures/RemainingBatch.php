<?php

declare(strict_types=1);

namespace Tests\Fixtures;

use App\Actions\ReceiveOfferWebhookAction;
use App\Models\Agent;
use App\Models\ChannelGroup;
use App\Models\Offer;
use App\Models\VkProduct;
use App\Models\VkUser;
use App\Models\VkWallPost;
use App\Services\Posting\Recovery\RemainingPublications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class RemainingBatch
{
    public static function seed(?int $only = null): void
    {
        foreach (range(11, 16) as $group) {
            ChannelGroup::create(['channel' => 'vk', 'group_id' => $group, 'city' => 2]);
        }
        foreach (RemainingPublications::plans($only) as $id => $p) {
            $agent = Agent::find($p['agent']) ?? Agent::factory()->create(['id' => $p['agent']]);
            $owner = 1000 + $agent->id;
            if (! $agent->vkUser) {
                VkUser::factory()->create(['agent_id' => $agent->id, 'vk_user_id' => $owner]);
                $agent->okAccount()->create(['profile_id' => (string) $owner, 'access_token' => 'fake-private',
                    'expires_at' => now()->addMonth()]);
            }
            $code = 'batch-'.Str::random(10);
            $ok = $p['channel'] === 'ok';
            foreach (array_unique([$p['offer'], $p['latest']]) as $sn) {
                $offer = Offer::factory()->create(['id' => $sn, 'agent_id' => $agent->id,
                    'offer_id' => 10000 + $id, 'code' => $code, 'deal' => $p['scenario'] === 'sale' ? 1 : 3,
                    'skip_reason' => $sn === $p['offer'] ? null : ReceiveOfferWebhookAction::SKIP_REASON_DUPLICATE]);
                if ($sn === $p['source']) {
                    for ($i = 1; $i <= $p['count']; $i++) {
                        $offer->images()->create(['original_url' => "https://kyzyl.brokerplus.ru/images/{$sn}/{$i}.jpg",
                            'sort_order' => $i]);
                    }
                }
            }
            $date = '2026-12-'.$p['day'].' 09:00:00';
            DB::table('publications')->insert(['id' => $id, 'channel' => $p['channel'], 'offer_id' => $p['offer'],
                'scenario' => $p['scenario'], 'created_at' => $date, 'updated_at' => $date]);
            $first = $p['targets'][0] - ($ok ? 0 : 3);
            $types = $ok ? ['post', 'moment'] : ['upload_images', 'post', 'repost', 'loop_story', 'comment', 'create_product'];
            foreach ($types as $i => $type) {
                $task = $first + $i;
                DB::table('publication_tasks')->insert([
                    'id' => $task, 'publication_id' => $id, 'type' => $p['channel'].'_'.$type,
                    'status' => $type === 'moment' ? 'waiting' : (in_array($task, $p['targets']) ? 'failed' : 'success'),
                    'dependent_task_id' => $i === 0 ? null : ($i === 1 ? $first : $first + 1),
                    'operation' => $ok ? $type : null, 'action_key' => $ok ? $type : null,
                    'destination' => $ok ? 'profile' : null,
                    'error' => in_array($task, $p['targets']) ? 'private-error' : null,
                    'created_at' => $date, 'updated_at' => $date,
                ]);
            }
            if (! $ok) {
                $post = VkWallPost::factory()->forOffer($p['offer'])->forTask($first + 1)->create(['owner_id' => $owner]);
                DB::table('publication_tasks')->where('id', $first + 1)->update(['external_id' => $post->id]);
            }
            if ($id === 96) {
                foreach (range(11, 14) as $group) {
                    VkProduct::create(['task_id' => 487, 'offer_id' => 192, 'group_id' => $group,
                        'agent_id' => 60, 'product_id' => 400 + $group]);
                }
            }
        }
    }
}
