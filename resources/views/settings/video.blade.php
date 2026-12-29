<div>
    <form method="POST" action="{{ route('misc.video.update') }}" class="space-y-5">
        @csrf
        @method('PUT')
        <div>
            <input type="hidden" name="upload_enabled" value="0">
            <label class="inline-flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" name="upload_enabled" value="1" aria-describedby="upload-video-description" @checked(old('upload_enabled', $videoSettings['upload_enabled']))>
                Загружать видео в профиль ВКонтакте
            </label>
            <p id="upload-video-description" class="mt-1 text-sm text-gray-600">При выключении новые загрузки не создаются, а уже запланированные приостанавливаются.</p>
        </div>
        <div>
            <input type="hidden" name="delete_on_archive" value="0">
            <label class="inline-flex items-center gap-2 text-sm font-medium">
                <input type="checkbox" name="delete_on_archive" value="1" aria-describedby="delete-video-description" @checked(old('delete_on_archive', $videoSettings['delete_on_archive']))>
                Удалять видео после архивации объекта
            </label>
            <p id="delete-video-description" class="mt-1 text-sm text-gray-600">Если активно, после архивации объекта все видео по нему будут удалены со страницы пользователя</p>
        </div>
        @foreach ($errors->video->all() as $error)
            <p role="alert" class="text-sm text-red-600">{{ $error }}</p>
        @endforeach
        <button type="submit" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700">Сохранить</button>
        @if (session('video_saved'))
            <p role="status" class="text-sm text-green-700">{{ session('video_saved') }}</p>
        @endif
    </form>
</div>
