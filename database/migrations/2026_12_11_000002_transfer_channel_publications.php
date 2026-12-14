<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('offer_channel_runs')) {
            return;
        }
        // Preserve the existing journal and receipt keys before removing its storage.
        DB::transaction(function (): void {
            foreach (DB::table('offer_channel_runs')->orderBy('id')->get() as $run) {
                $attributes = [
                    'channel' => $run->channel, 'scenario' => $run->scenario,
                    'state' => match ($run->state) {
                        'vk_tasks', 'pending', 'success', 'failed' => 'tasks',
                        default => $run->state,
                    },
                    'reason' => $run->state === 'failed' ? null : $run->reason, 'updated_at' => $run->updated_at,
                ];
                $id = $run->publication_id ?? DB::table('publications')->where('offer_id', $run->offer_id)->where('channel', $run->channel)->value('id')
                    ?? DB::table('publications')->insertGetId($attributes + [
                        'offer_id' => $run->offer_id, 'created_at' => $run->created_at,
                    ]);
                DB::table('publications')->where('id', $id)->update($attributes);
                if ($run->channel === 'vk') {
                    continue;
                }
                $results = json_decode($run->results ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $actions = json_decode($run->plan ?? '[]', true, flags: JSON_THROW_ON_ERROR);
                $tasks = [];
                $failed = false;
                foreach ($actions as $action) {
                    $key = $action['id'];
                    $done = isset($results[$key]);
                    $error = ! $done && ! $failed && $run->state === 'failed';
                    $failed = $failed || $error;
                    $parent = $tasks[$action['depends_on'][0] ?? ''] ?? null;
                    $status = $done ? 'success' : ($error ? 'failed' : ($parent ? 'waiting' : 'pending'));
                    if ($parent && DB::table('publication_tasks')->where('id', $parent)->value('status') === 'success' && ! $error && ! $done) {
                        $status = 'pending';
                    }
                    $type = $run->channel !== 'ok' ? 'channel_action' : match ($action['operation']) {
                        'post' => 'ok_post', 'moment' => 'ok_moment', 'reshare' => 'ok_repost',
                        'product' => 'ok_product', 'close' => 'ok_close_product',
                    };
                    $existing = DB::table('publication_tasks')->where('publication_id', $id)->where('action_key', $key)->value('id');
                    if ($existing !== null) {
                        $tasks[$key] = $existing;

                        continue;
                    }
                    $tasks[$key] = DB::table('publication_tasks')->insertGetId([
                        'publication_id' => $id, 'type' => $type, 'status' => $status,
                        'action_key' => $key, 'operation' => $action['operation'],
                        'destination' => $action['destination'], 'dependent_task_id' => $parent,
                        'external_id' => $done ? $results[$key] : null,
                        'error' => $error ? $run->reason : null,
                        'idempotency_key' => "offer-channel:{$run->id}:{$key}",
                        'result' => $action['operation'] === 'moment' ? json_encode(array_intersect_key($results,
                            array_flip(['moment_repeated_at', 'repeated_moment'])), JSON_THROW_ON_ERROR) : null,
                        'created_at' => $run->created_at, 'updated_at' => $run->updated_at,
                    ]);
                }
                // Old loop receipts refer to the former journal ID.
                DB::table('publications')->where('id', $id)->update([
                    'metadata' => json_encode(['legacy_run_id' => $run->id], JSON_THROW_ON_ERROR),
                ]);
            }
        });
        // Jobs serialized by the removed executor contain runId, not taskId.
        // Their pending actions will be enqueued by posting:recover instead.
        if (Schema::hasTable('jobs')) {
            DB::table('jobs')->orderBy('id')->eachById(function ($job): void {
                $payload = json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR);
                if (in_array($payload['displayName'] ?? '', ['App\\Jobs\\SendOfferChannel', 'App\\Jobs\\CreateOkPostJob'], true)
                    && str_contains($payload['data']['command'] ?? '', 'runId')) {
                    DB::table('jobs')->where('id', $job->id)->delete();
                }
            });
        }
        Schema::drop('offer_channel_runs');
    }

    public function down(): void
    {
        // The obsolete execution mechanism is intentionally not recreated.
    }
};
