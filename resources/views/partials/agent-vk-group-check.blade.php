<button type="button" id="open-vk-group-check" class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100" aria-haspopup="dialog">
    Проверить доступность групп
</button>

<dialog id="vk-group-check" aria-labelledby="vk-group-check-title"
        data-url="{{ url('/agents/' . $agent->id . '/vk-group-check') }}" data-csrf="{{ csrf_token() }}"
        class="m-auto w-[calc(100%-2rem)] max-w-lg rounded-lg p-5 shadow-lg backdrop:bg-black/50">
    <h3 id="vk-group-check-title" class="mb-4 text-lg font-bold">Доступность групп ВКонтакте</h3>

    @if (count($groups))
        <div class="max-h-[50vh] overflow-auto">
            <table class="w-full text-sm">
                <thead class="sticky top-0 bg-gray-50">
                    <tr>
                        <th scope="col" class="px-3 py-2 text-left">Группа</th>
                        <th scope="col" class="px-3 py-2 text-center">Доступность</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($groups as $group)
                        <tr class="border-t border-gray-200">
                            <td class="px-3 py-2">
                                {{ $group['name'] }}
                                <a href="https://vk.com/club{{ $group['id'] }}" target="_blank" rel="noopener noreferrer"
                                   class="text-blue-700 underline">{{ $group['id'] }}</a>
                            </td>
                            <td data-group-id="{{ $group['id'] }}" class="px-3 py-2 text-center">
                                <span class="cursor-pointer" data-state="loading" hidden title="Проверяется">
                                    <span class="inline-flex align-middle" aria-hidden="true">@include('partials.task-icon-loading')</span>
                                    <span class="sr-only">Проверяется</span>
                                </span>
                                <span class="cursor-pointer" data-state="available" hidden title="Агент имеет право делать репосты">
                                    <span class="inline-flex align-middle" aria-hidden="true">@include('partials.task-icon-available')</span>
                                    <span class="sr-only">Агент имеет право делать репосты</span>
                                </span>
                                <span class="cursor-pointer" data-state="unavailable" hidden title="У агента нет права делать репост в эту группу">
                                    <span class="inline-flex align-middle" aria-hidden="true">@include('partials.task-icon-unavailable')</span>
                                    <span class="sr-only">У агента нет права делать репост в эту группу</span>
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <p class="text-sm text-gray-600">Группы ВКонтакте пока не добавлены.</p>
    @endif

    <p data-check-status role="status" hidden class="mt-4 text-sm"></p>

    <div class="mt-5 flex flex-wrap justify-end gap-2">
        <button type="button" data-close-check class="rounded-md border border-gray-300 px-4 py-2 text-sm font-medium hover:bg-gray-100">Закрыть</button>
        <button type="button" data-start-check @disabled(!count($groups))
                class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-50">Проверить</button>
    </div>
</dialog>

@push('scripts')
    <script>
        (function () {
            const dialog = document.getElementById('vk-group-check');
            const start = dialog.querySelector('[data-start-check]');
            const status = dialog.querySelector('[data-check-status]');
            const rows = dialog.querySelectorAll('[data-group-id]');

            function updateRows(groups, checking) {
                for (const row of rows) {
                    const available = groups[row.dataset.groupId];
                    let state = checking ? 'loading' : null;
                    if (typeof available === 'boolean') {
                        state = available ? 'available' : 'unavailable';
                    }
                    for (const icon of row.querySelectorAll('[data-state]')) {
                        icon.hidden = icon.dataset.state !== state;
                    }
                }
            }

            async function request(url, method = 'GET') {
                const response = await fetch(url, {
                    method,
                    cache: 'no-store',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': dialog.dataset.csrf,
                    },
                    signal: AbortSignal.timeout(15000),
                });
                const data = await response.json().catch(() => ({}));
                if (!response.ok) {
                    throw new Error(data.message || 'Не удалось проверить доступность групп.');
                }
                return data;
            }

            document.getElementById('open-vk-group-check').addEventListener('click', () => dialog.showModal());
            dialog.querySelector('[data-close-check]').addEventListener('click', () => dialog.close());
            start.addEventListener('click', async () => {
                let groups = {};
                start.disabled = true;
                status.hidden = false;
                status.classList.remove('text-red-700');
                status.textContent = 'Проверяем доступность групп…';
                updateRows(groups, true);

                try {
                    const {id} = await request(dialog.dataset.url, 'POST');
                    if (!id) {
                        throw new Error('Не удалось запустить проверку.');
                    }
                    const url = dialog.dataset.url + '/' + encodeURIComponent(id);
                    const deadline = Date.now() + 180000;
                    while (Date.now() < deadline) {
                        await new Promise(resolve => setTimeout(resolve, 1500));
                        const result = await request(url);
                        groups = result.groups ?? groups;
                        if (result.status === 'done') {
                            status.textContent = 'Проверка завершена.';
                            return;
                        }
                        if (result.status !== 'pending') {
                            throw new Error(result.message || 'Не удалось завершить проверку.');
                        }
                        updateRows(groups, true);
                    }
                    throw new Error('Проверка заняла слишком много времени. Попробуйте позже.');
                } catch (error) {
                    status.classList.add('text-red-700');
                    status.textContent = error.name === 'TimeoutError' || error.name === 'TypeError'
                        ? 'Не удалось получить ответ от сервера. Попробуйте позже.'
                        : error.message;
                } finally {
                    updateRows(groups, false);
                    start.disabled = false;
                }
            });
        })();
    </script>
@endpush
