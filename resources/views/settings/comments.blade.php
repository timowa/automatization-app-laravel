<div>
    <div class="standard-text-field" data-comment-editor>
        <label for="comment-body" class="block text-sm font-medium mb-2">Текст комментария</label>
        <div class="flex flex-wrap gap-2 mb-2" data-placeholder-badges>
            @foreach ($commentPlaceholders as $placeholder)
                <button
                    type="button"
                    class="placeholder-badge px-2.5 py-1 text-xs font-medium rounded-full bg-white border border-gray-300 text-gray-700 hover:bg-gray-50"
                    data-placeholder="{{ '{'.'{'.$placeholder['key'].'}'.'}' }}"
                >{{ $placeholder['label'] }}</button>
            @endforeach
        </div>
        <div class="relative">
            <textarea
                id="comment-body"
                rows="5"
                class="w-full border border-gray-300 rounded-2xl px-4 py-3 pr-14 pb-12 text-sm resize-y min-h-[120px] focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-blue-500"
                data-comment-textarea
            ></textarea>
            <button
                type="button"
                class="absolute bottom-3 right-3 w-9 h-9 rounded-full bg-blue-600 text-white flex items-center justify-center shadow hover:bg-blue-700 disabled:opacity-50"
                title="Сохранить"
                data-save-comment
                aria-label="Сохранить"
            >
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-5 h-5">
                    <path fill-rule="evenodd" d="M16.704 4.153a.75.75 0 0 1 .143 1.052l-8 10.5a.75.75 0 0 1-1.127.075l-4.5-4.5a.75.75 0 0 1 1.06-1.06l3.894 3.893 7.48-9.817a.75.75 0 0 1 1.05-.143Z" clip-rule="evenodd" />
                </svg>
            </button>
        </div>
        <p class="mt-1 text-xs min-h-[1rem]" data-comment-feedback></p>
        <input type="hidden" data-editing-comment-id value="">
    </div>

    <div class="mt-6">
        <h2 class="text-sm font-medium mb-2">Созданные комментарии</h2>
        <ul
            id="standard-comments-list"
            class="border border-gray-200 rounded-2xl divide-y divide-gray-100 max-h-80 overflow-y-auto bg-gray-50"
        >
            @forelse ($comments as $comment)
                <li class="flex items-start gap-3 px-4 py-3 bg-white" data-comment-id="{{ $comment->id }}">
                    <p class="flex-1 text-sm whitespace-pre-wrap break-words" data-comment-body>{{ $comment->body }}</p>
                    <div class="flex gap-1 shrink-0">
                        <button type="button" class="p-1.5 rounded-full text-gray-500 hover:bg-gray-100 hover:text-blue-600" title="Редактировать" data-edit-comment aria-label="Редактировать">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4">
                                <path d="m2.695 14.762-1.262 3.155a.5.5 0 0 0 .65.65l3.155-1.262a4 4 0 0 0 1.343-.886L17.5 5.5a2.121 2.121 0 0 0-3-3L3.58 13.42a4 4 0 0 0-.885 1.343Z" />
                            </svg>
                        </button>
                        <button type="button" class="p-1.5 rounded-full text-gray-500 hover:bg-red-50 hover:text-red-600" title="Удалить" data-delete-comment aria-label="Удалить">
                            <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4">
                                <path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" />
                            </svg>
                        </button>
                    </div>
                </li>
            @empty
                <li class="px-4 py-6 text-sm text-gray-500 text-center" data-comments-empty>Пока нет комментариев</li>
            @endforelse
        </ul>
    </div>
</div>
