<div>
    <p class="text-sm font-medium">ID профиля</p>
    @if (filled($profileId))
        <button type="button" class="max-w-full break-all text-left text-blue-700 underline underline-offset-2" data-copy-profile-id="{{ $profileId }}" aria-label="Скопировать ID профиля {{ $profileId }}">{{ $profileId }}</button>
        <span class="text-sm text-gray-600" role="status"></span>
    @elseif ($connected)
        <p class="text-sm text-gray-600">Обновите токен, чтобы получить ID профиля.</p>
    @else
        <p class="text-sm text-gray-600">Аккаунт не подключен</p>
    @endif
</div>
