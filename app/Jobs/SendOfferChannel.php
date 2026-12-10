<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\OfferChannelRun;
use App\Services\Ok\UnconfirmedOkPublication;
use App\Services\Posting\ChannelRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;
use Timowae\OkSdk\Exception\ApiException;
use Timowae\OkSdk\Exception\HttpException;
use Timowae\OkSdk\Exception\SdkException;
use Timowae\OkSdk\Exception\UnexpectedResponseException;

class SendOfferChannel implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $runId) {}

    public function handle(ChannelRegistry $channels): void
    {
        while (DB::transaction(function () use ($channels): bool {
            $run = OfferChannelRun::lockForUpdate()->find($this->runId);
            if ($run?->state !== 'pending') {
                return false;
            }

            $offer = $run->offer;
            $reason = $channels->unavailableReason($run->channel, $offer->agent);
            if ($reason !== null) {
                $run->update(['state' => 'skipped', 'reason' => $reason]);

                return false;
            }

            $handler = $channels->handler($run->channel);
            $results = $run->results ?? [];
            foreach ($run->plan as $action) {
                $id = $action['id'];
                if (isset($results[$id])) {
                    continue;
                }

                if (! $handler->supports($action['operation'])) {
                    $run->update(['state' => 'skipped', 'reason' => 'Действие больше недоступно']);

                    return false;
                }

                try {
                    $results[$id] = $handler->send(
                        $offer,
                        $action['operation'],
                        $action['destination'],
                        array_intersect_key($results, array_flip($action['depends_on'] ?? [])),
                        "offer-channel:{$run->id}:{$id}",
                        $run->scenario,
                    );
                    if ($results[$id] === '') {
                        throw new RuntimeException('Missing external ID');
                    }
                } catch (Throwable $e) {
                    $reason = $e instanceof UnconfirmedOkPublication
                        ? 'Одноклассники не подтвердили отправку. Проверьте личную страницу агента.'
                        : 'Не удалось отправить публикацию';
                    $run->update(['state' => 'failed', 'reason' => $reason]);
                    Log::channel('job')->warning('Ошибка отправки публикации', ['run_id' => $run->id]);
                    $error = $e instanceof UnconfirmedOkPublication && $e->getPrevious() instanceof SdkException
                        ? $e->getPrevious()
                        : $e;
                    $context = [
                        'error_type' => $e::class,
                        'exception' => $run->channel === 'ok' ? $error : null,
                        'run_id' => $run->id,
                        'offer_id' => $offer->id,
                        'agent_id' => $offer->agent_id,
                        'channel' => $run->channel,
                        'scenario' => $run->scenario,
                        'action_id' => $id,
                        'action_operation' => $action['operation'],
                        'destination' => $action['destination'],
                    ];

                    if ($error instanceof SdkException) {
                        $context['operation'] = $error->operation;
                    }

                    if ($error instanceof ApiException || $error instanceof HttpException || $error instanceof UnexpectedResponseException) {
                        $context['http_status'] = $error->httpStatus;
                    }

                    if ($error instanceof ApiException) {
                        $context['ok_error_code'] = $error->okCode;
                        $context['ok_error_message'] = $error->apiMessage;
                        $context['ok_error_field'] = $error->errorField;
                    }

                    Log::channel(config("posting.channels.{$run->channel}.log_channel", 'posting'))
                        ->error('Ошибка отправки публикации', $context);

                    return false;
                }

                $run->update(['results' => $results]);

                return true;
            }

            $run->update(['state' => 'success', 'reason' => null]);
            Log::channel('job')->info('Публикация отправлена', ['run_id' => $run->id, 'channel' => $run->channel]);

            return false;
        })) {
            // Each completed action is committed before the next external call.
        }
    }
}
