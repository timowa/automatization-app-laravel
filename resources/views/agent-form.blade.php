
@extends('layout')

@section('title', $agent->exists ? 'Редактировать агента' : 'Добавить агента')

@section('content')
    @php
        $isCreate = !$agent->exists;
        $formAction = $isCreate ? '/agents' : '/agents/save/' . $agent->id;
        $submitLabel = $isCreate ? 'Создать' : 'Сохранить';
    @endphp

    <div class="max-w-xl mx-auto bg-white p-6 rounded shadow">
        <h2 class="text-xl font-bold mb-4">{{ $isCreate ? 'Добавить агента' : 'Агент ' . $agent->name }}</h2>

        <form id="agent-form" action="{{ $formAction }}" method="POST" class="ajaxForm">
            @csrf
            <div class="mb-4">
                <label for="agent-phone" class="block text-sm font-medium mb-1">Телефон</label>
                <input type="tel" id="agent-phone" name="phone" value="{{ $agent->phone }}" placeholder="+7 XXX XXX-XX-XX" class="w-full border rounded px-3 py-2">
            </div>

            <div class="mb-4">
                <label for="agent-name" class="block text-sm font-medium mb-1">ФИО</label>
                <input type="text" id="agent-name" name="name" value="{{ $agent->name }}" class="w-full border rounded px-3 py-2">
            </div>

        </form>

        @if (!$isCreate)
            @if (session('posting_status'))
                <p role="status" class="mt-4 text-sm text-green-700">{{ session('posting_status') }}</p>
            @endif

            <fieldset class="mt-5 min-w-0 space-y-3 rounded-lg border border-gray-300 px-4 pb-4">
                <legend class="px-2">
                    <img src="{{ asset('icons/vk.svg') }}" width="32" height="32" alt="ВКонтакте">
                </legend>

                @include('partials.agent-profile-id', ['profileId' => $vkUser->vk_user_id, 'connected' => $vkUser->exists])

                @isset($postingChannels['vk'])
                    @include('partials.agent-posting-toggle', ['channel' => 'vk', 'posting' => $postingChannels['vk']])
                @endisset

                <div class="flex flex-wrap gap-2">
                    <a href="/agents/change-token/{{ $agent->id }}" class="rounded-md bg-[#0065d1] px-4 py-2 text-sm font-medium text-white hover:bg-[#0054af]">Обновить токен</a>
                    <button type="button" class="check-token-permissions rounded-md border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100 disabled:opacity-50" data-url="/agents/token-permissions/{{ $agent->id }}" data-csrf="{{ csrf_token() }}">Получить права токена</button>
                </div>
            </fieldset>

            <fieldset class="mt-5 min-w-0 space-y-3 rounded-lg border border-gray-300 px-4 pb-4">
                <legend class="px-2">
                    <img src="{{ asset('icons/ok.svg') }}" width="32" height="32" alt="Одноклассники">
                </legend>

                @include('partials.agent-profile-id', ['profileId' => $okProfileId, 'connected' => $okConnected])

                @isset($postingChannels['ok'])
                    @include('partials.agent-posting-toggle', ['channel' => 'ok', 'posting' => $postingChannels['ok']])
                @endisset

                @if (session('ok_success'))
                    <p role="status" class="text-sm text-green-700">{{ session('ok_success') }}</p>
                @elseif (session('ok_error'))
                    <p role="alert" class="text-sm text-red-700">{{ session('ok_error') }}</p>
                @endif

                @if ($okConfigured)
                    <p class="text-sm text-gray-600">
                        Для подключения другого профиля выйдите из текущего
                        <a href="https://ok.ru/" target="_blank" rel="noopener noreferrer" class="underline">в Одноклассниках</a>,
                        войдите там в нужный профиль и вернитесь к этой форме.
                    </p>
                    <form action="{{ route('agents.ok.connect', $agent) }}" method="POST">
                        @csrf
                        <button type="submit" class="rounded-md bg-[#af4800] px-4 py-2 text-sm font-medium text-white hover:bg-[#943d00]">
                            {{ $okConnected ? 'Обновить токен' : 'Подключить Одноклассники' }}
                        </button>
                    </form>
                @else
                    <p class="text-sm text-gray-600">Подключение к Одноклассникам не настроено.</p>
                @endif
            </fieldset>
        @endif

        @if (!empty($statsByOffer))
            <hr class="my-6">
            <h3 class="text-lg font-bold mb-4">Статистика публикаций</h3>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm border">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-4 py-2 text-left border">Оффер / Сценарий</th>
                            <th class="px-4 py-2 text-center border">Просмотры</th>
                            <th class="px-4 py-2 text-center border">Репосты</th>
                            <th class="px-4 py-2 text-center border">Лайки</th>
                            <th class="px-4 py-2 text-center border">Комментарии</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($statsByOffer as $code => $offerData)
                            <tr class="bg-gray-100 font-semibold">
                                <td class="px-4 py-2 border">{{ $code }}</td>
                                <td class="px-4 py-2 text-center border">{{ $offerData['total']['views'] }}</td>
                                <td class="px-4 py-2 text-center border">{{ $offerData['total']['reposts'] }}</td>
                                <td class="px-4 py-2 text-center border">{{ $offerData['total']['likes'] }}</td>
                                <td class="px-4 py-2 text-center border">{{ $offerData['total']['comments'] }}</td>
                            </tr>
                            @foreach ($scenarioOrder as $scenarioValue)
                                @php
                                    $scenarioStats = $offerData['scenarios'][$scenarioValue] ?? null;
                                @endphp
                                @if ($scenarioStats)
                                    <tr>
                                        <td class="px-4 py-2 border pl-8">{{ \App\Enums\ScenarioType::from($scenarioValue)->label() }}</td>
                                        <td class="px-4 py-2 text-center border">{{ $scenarioStats['views'] }}</td>
                                        <td class="px-4 py-2 text-center border">{{ $scenarioStats['reposts'] }}</td>
                                        <td class="px-4 py-2 text-center border">{{ $scenarioStats['likes'] }}</td>
                                        <td class="px-4 py-2 text-center border">{{ $scenarioStats['comments'] }}</td>
                                    </tr>
                                @endif
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <section aria-label="Действия" class="mt-6 flex flex-wrap items-center gap-2 border-t pt-4 text-sm font-medium">
            @if (!$isCreate)
                <a href="/agents/{{ $agent->id }}/friends" class="rounded-md border border-gray-300 px-4 py-2 hover:bg-gray-100">Посмотреть друзей</a>
            @endif

            <a href="/agents" class="rounded-md border border-gray-300 px-4 py-2 hover:bg-gray-100">К списку агентов</a>

            @if (!$isCreate)
                <form id="delete-agent-form" action="/agents/delete/{{ $agent->id }}" method="POST" class="ajaxForm">
                    @csrf
                    <input type="hidden" name="password" value="">
                    <button type="button" class="rounded-md border border-red-300 px-4 py-2 text-red-700 hover:bg-red-50" data-delete-agent="{{ $agent->name }}">Удалить агента</button>
                </form>
            @endif
        </section>
        <button type="submit" form="agent-form" class="mt-4 w-full rounded bg-blue-600 py-2 text-white hover:bg-blue-700">{{ $submitLabel }}</button>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const PREFIX = '+7 ';

            function formatPhone(value) {
                let digits = value.replace(/\D/g, '');
                if (digits.length && digits[0] === '8') {
                    digits = '7' + digits.slice(1);
                }
                if (digits.length && digits[0] !== '7') {
                    digits = '7' + digits;
                }
                digits = digits.slice(0, 11);

                let result = PREFIX;
                const rest = digits.slice(1);
                if (rest.length > 0) result += rest.slice(0, 3);
                if (rest.length > 3) result += ' ' + rest.slice(3, 6);
                if (rest.length > 6) result += '-' + rest.slice(6, 8);
                if (rest.length > 8) result += '-' + rest.slice(8, 10);

                return result;
            }

            document.querySelectorAll('input[name="phone"]').forEach(function (input) {
                input.value = formatPhone(input.value);
                input.addEventListener('input', function () {
                    const formatted = formatPhone(input.value);
                    if (input.value !== formatted) {
                        input.value = formatted;
                    }
                });
            });

            document.querySelector('[data-delete-agent]')?.addEventListener('click', function () {
                deleteAgent(this.dataset.deleteAgent, this.form.id);
            });

            document.querySelectorAll('[data-copy-profile-id]').forEach(function (button) {
                button.addEventListener('click', async function () {
                    const status = button.nextElementSibling;
                    status.textContent = '';

                    try {
                        await navigator.clipboard.writeText(button.dataset.copyProfileId);
                        status.textContent = 'Скопировано';
                    } catch {
                        const range = document.createRange();
                        range.selectNodeContents(button);
                        const selection = window.getSelection();
                        selection.removeAllRanges();
                        selection.addRange(range);
                        status.textContent = document.execCommand('copy')
                            ? 'Скопировано'
                            : 'Скопируйте выделенный ID вручную';
                    }
                });
            });

            document.querySelectorAll('.check-token-permissions').forEach(function (button) {
                button.addEventListener('click', function () {
                    button.disabled = true;
                    const originalText = button.textContent;
                    button.textContent = 'Загрузка...';

                    fetch(button.dataset.url, {
                        method: 'POST',
                        headers: {
                            'X-CSRF-TOKEN': button.dataset.csrf,
                            'X-Requested-With': 'XMLHttpRequest',
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                    })
                    .then(r => r.json())
                    .then(data => {
                        let messages = data.messages || [];
                        if (!messages.length && data.message) {
                            messages = [data.message];
                        }
                        if (messages.length) {
                            alert(messages.join('\n'));
                        }
                    })
                    .catch(err => {
                        alert('Ошибка запроса');
                        console.error(err);
                    })
                    .finally(() => {
                        button.disabled = false;
                        button.textContent = originalText;
                    });
                });
            });
        })();
    </script>
@endpush
