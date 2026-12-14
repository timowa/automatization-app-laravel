@if (session('group_status'))
    <p role="status" class="mb-4 text-sm text-green-700">{{ session('group_status') }}</p>
@endif

<h2 class="mb-3 text-lg font-semibold">{{ $editingGroup ? 'Редактировать группу' : 'Добавить группу' }}</h2>

<form method="POST" action="{{ $editingGroup ? route('misc.groups.update', $editingGroup->id) : route('misc.groups.store') }}"
      class="mb-6 grid gap-3 md:grid-cols-3">
    @csrf
    @if ($editingGroup)
        @method('PUT')
    @endif

    <div>
        <label for="channel-group-channel" class="mb-1 block text-sm font-medium">Канал</label>
        <select id="channel-group-channel" name="channel" required class="w-full rounded border border-gray-300 px-3 py-2">
            <option value="">Выберите канал</option>
            @foreach ($groupChannels as $channel)
                <option value="{{ $channel->value }}" @selected(old('channel', $editingGroup?->channel) === $channel->value)>{{ $channel->label() }}</option>
            @endforeach
        </select>
        @error('channel') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="channel-group-city" class="mb-1 block text-sm font-medium">Город</label>
        <select id="channel-group-city" name="city" required class="w-full rounded border border-gray-300 px-3 py-2">
            <option value="">Выберите город</option>
            @foreach ($groupCities as $city)
                <option value="{{ $city->value }}" @selected((string) old('city', $editingGroup?->city) === (string) $city->value)>{{ $city->label() }}</option>
            @endforeach
        </select>
        @error('city') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
    </div>

    <div>
        <label for="channel-group-id" class="mb-1 block text-sm font-medium">ID группы</label>
        <input id="channel-group-id" name="group_id" inputmode="numeric" pattern="[1-9][0-9]*" required
               value="{{ old('group_id', $editingGroup?->group_id) }}" class="w-full rounded border border-gray-300 px-3 py-2">
        @error('group_id') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
    </div>

    <div class="flex items-center gap-3 md:col-span-3">
        <button type="submit" class="rounded bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">
            {{ $editingGroup ? 'Сохранить' : 'Добавить группу' }}
        </button>
        @if ($editingGroup)
            <a href="{{ route('misc', ['tab' => 'groups']) }}" class="text-sm text-gray-700 hover:underline">Отмена</a>
        @endif
    </div>
</form>

@if ($groups->isEmpty())
    <p class="text-sm text-gray-600">Групп пока нет.</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead class="border-b border-gray-200 text-gray-700">
                <tr>
                    <th scope="col" class="px-3 py-2">Канал</th>
                    <th scope="col" class="px-3 py-2">Город</th>
                    <th scope="col" class="px-3 py-2">ID группы</th>
                    <th scope="col" class="px-3 py-2">Действия</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-200">
                @foreach ($groups as $group)
                    <tr>
                        <td class="px-3 py-2">{{ \App\Enums\PostingChannel::tryFrom($group->channel)?->label() ?? $group->channel }}</td>
                        <td class="px-3 py-2">{{ \App\Enums\City::tryFrom($group->city)?->label() ?? $group->city }}</td>
                        <td class="whitespace-nowrap px-3 py-2">{{ $group->group_id }}</td>
                        <td class="px-3 py-2">
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                                <a href="{{ route('misc', ['tab' => 'groups', 'edit' => $group->id]) }}" class="text-blue-700 hover:underline">Редактировать</a>
                                <form method="POST" action="{{ route('misc.groups.destroy', $group->id) }}"
                                      onsubmit="return confirm('Удалить группу из списка?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-red-700 hover:underline">Удалить</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
