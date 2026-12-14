<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Services\Ok\AgentOkAuthorization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Timowae\OkSdk\Auth\OAuthClient;
use Timowae\OkSdk\Exception\AuthenticationException;
use Timowae\OkSdk\Exception\SdkException;

class AgentOkController extends Controller
{
    public const SESSION_KEY = 'agent_ok_oauth';

    public function start(Request $request, Agent $agent, AgentOkAuthorization $authorization): RedirectResponse
    {
        if (! $authorization->isConfigured()) {
            return $this->connectionError($agent->id, 'Подключение к Одноклассникам не настроено.');
        }

        $state = OAuthClient::createState();

        try {
            $url = $authorization->authorizationUrl($state, $agent);
        } catch (InvalidArgumentException) {
            return $this->connectionError($agent->id, 'Проверьте настройки подключения к Одноклассникам.');
        }

        $request->session()->put(self::SESSION_KEY, [
            'state' => $state,
            'agent_id' => $agent->id,
            'expires_at' => now()->addMinutes(10)->getTimestamp(),
        ]);

        return redirect()->away($url);
    }

    public function callback(Request $request, AgentOkAuthorization $authorization): RedirectResponse
    {
        $pending = $request->session()->get(self::SESSION_KEY);
        $callback = $request->query();
        $state = $callback['state'] ?? null;

        if ($pending === null) {
            return redirect('/agents');
        }

        $agentId = $pending['agent_id'];
        if (! is_string($state) || ! hash_equals($pending['state'], $state)) {
            return $this->connectionError($agentId, 'Не удалось подтвердить вход. Начните подключение заново.');
        }

        $request->session()->forget(self::SESSION_KEY);

        if ($pending['expires_at'] <= now()->getTimestamp()) {
            return $this->connectionError($agentId, 'Время на подключение истекло. Попробуйте ещё раз.');
        }

        $agent = Agent::find($agentId);
        if ($agent === null) {
            return redirect('/agents');
        }

        try {
            $authorization->connect($agent, $callback, $pending['state']);
        } catch (SdkException|InvalidArgumentException $exception) {
            $reason = $exception instanceof AuthenticationException ? $exception->reason : null;
            if ($reason === 'access_denied') {
                return $this->connectionError($agentId, 'Подключение к Одноклассникам отменено.');
            }

            Log::channel('job')->warning('Не удалось подключить Одноклассники', ['agent_id' => $agentId]);
            Log::channel('ok-auth')->warning('Не удалось подключить Одноклассники', [
                'agent_id' => $agentId,
                'exception' => $exception::class,
                'reason' => $reason,
            ]);

            return $this->connectionError($agentId, 'Не удалось подключить Одноклассники. Попробуйте ещё раз.');
        }

        return redirect()->route('agents.edit', $agentId)
            ->with('ok_success', 'Одноклассники подключены.');
    }

    private function connectionError(int $agentId, string $message): RedirectResponse
    {
        return redirect()->route('agents.edit', $agentId)->with('ok_error', $message);
    }
}
