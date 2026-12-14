<div class="misc-panel hidden space-y-6" data-panel="groups">
    <div>
        <h2 class="text-lg font-semibold">Группы для публикаций</h2>
        <p class="mt-1 text-sm text-gray-600">Список общий для всех агентов. Объекты из Абакана публикуются в группах обоих городов, из Кызыла — только в кызыльских.</p>
    </div>

    @if (session('group_status'))
        <p role="status" class="rounded-lg bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('group_status') }}</p>
    @endif

    <form method="POST" class="rounded-xl bg-gray-50 p-4 space-y-4"
          action="{{ $editingGroup ? route('misc.groups.update', $editingGroup->id) : route('misc.groups.store') }}">
        @csrf
        @if ($editingGroup)
            @method('PUT')
            <h3 class="font-medium">Редактирование группы {{ $editingGroup->group_id }}</h3>
        @endif
        <div class="flex flex-wrap items-end gap-3">
            <label class="flex flex-col gap-1 text-sm font-medium grow">
                Площадка
                <select name="channel" required class="rounded-lg border border-gray-300 bg-white px-3 h-10">
                    @foreach ($groupChannels as $channel)
                        <option value="{{ $channel->value }}" @selected(old('channel', $editingGroup?->channel) === $channel->value)>{{ $channel->label() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1 text-sm font-medium grow">
                Город
                <select name="city" required class="rounded-lg border border-gray-300 bg-white px-3 h-10">
                    @foreach ($cities as $city)
                        <option value="{{ $city->value }}" @selected(old('city', $editingGroup?->city) == $city->value)>{{ $city->label() }}</option>
                    @endforeach
                </select>
            </label>
            <label class="flex flex-col gap-1 text-sm font-medium grow">
                ID группы
                <input type="text" name="group_id" inputmode="numeric" required pattern="[1-9][0-9]*" maxlength="19"
                       class="h-10 rounded-lg border border-gray-300 bg-white px-3" placeholder="Например, 123456789"
                       value="{{ old('group_id', $editingGroup?->group_id) }}">
            </label>
            <button type="submit" class="h-10 rounded-lg bg-blue-600 px-4 text-sm font-medium text-white hover:bg-blue-700">
                {{ $editingGroup ? 'Сохранить' : 'Добавить группу' }}
            </button>
            @if ($editingGroup)
                <a href="{{ route('misc', ['tab' => 'groups']) }}" class="px-3 py-2 text-sm text-gray-600 hover:underline">Отмена</a>
            @endif
        </div>
        @foreach ($errors->all() as $message)
            <p role="alert" class="text-sm text-red-700">{{ $message }}</p>
        @endforeach
    </form>

    <div class="grid gap-5 lg:grid-cols-2">
        @foreach ($groupChannels as $channel)
            @php($rows = $groups->get($channel->value, collect()))
            <section class="rounded-xl border border-gray-200 overflow-hidden">
                <h3 class="flex items-center gap-2 px-4 py-3 font-semibold bg-gray-50">
                    <img src="{{ asset('icons/'.$channel->value.'.svg') }}" width="22" height="22" alt="">
                    {{ $channel->label() }}
                    <span class="ml-auto text-sm font-normal text-gray-500">{{ $rows->count() }}</span>
                </h3>
                <ul class="divide-y divide-gray-100">
                    @forelse ($rows as $row)
                        <li class="flex flex-wrap items-center gap-3 px-4 py-3 text-sm">
                            <div class="grow">
                                <div class="font-medium tabular-nums">{{ $row->group_id }}</div>
                                <div class="text-gray-500">{{ \App\Enums\City::tryFrom($row->city)?->label() ?? 'Город не указан' }}</div>
                            </div>
                            <a href="{{ route('misc', ['tab' => 'groups', 'edit' => $row->id]) }}" class="text-blue-700 hover:underline">Изменить</a>
                            <form method="POST" action="{{ route('misc.groups.destroy', $row->id) }}"
                                  onsubmit="return confirm('Удалить группу {{ $row->group_id }} из списка «{{ $channel->label() }}»?')">
                                @csrf
                                @method('DELETE')
                                <button class="text-red-600 hover:underline" type="submit">Удалить</button>
                            </form>
                        </li>
                    @empty
                        <li class="px-4 py-6 text-sm text-center text-gray-500">Пока нет групп</li>
                    @endforelse
                </ul>
                @if ($channel === \App\Enums\PostingChannel::OK)
                    <p class="border-t border-gray-100 p-4 text-sm text-gray-600">Если агент подключил Одноклассники до добавления первой группы, обновите токен в его карточке, чтобы разрешить публикации в группах.</p>
                @endif
            </section>
        @endforeach
    </div>
</div>
