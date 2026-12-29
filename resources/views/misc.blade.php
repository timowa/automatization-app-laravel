@extends('layout')

@section('title', config('admin-settings.'.$section))

@section('content')
    <div class="bg-white rounded-xl shadow p-6">
        <h1 class="text-2xl font-bold mb-6">{{ config('admin-settings.'.$section) }}</h1>
        @include('settings.'.$section)
    </div>
@endsection

@if (! in_array($section, ['groups', 'video'], true))
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || document.querySelector('input[name="_token"]')?.value
        || '{{ csrf_token() }}';

    function setFeedback(el, message, isError) {
        if (!el) return;
        el.textContent = message || '';
        el.className = 'mt-1 text-xs min-h-[1rem] ' + (isError ? 'text-red-600' : 'text-green-600');
    }

    function insertAtCursor(textarea, text) {
        const start = textarea.selectionStart ?? textarea.value.length;
        const end = textarea.selectionEnd ?? textarea.value.length;
        const before = textarea.value.slice(0, start);
        const after = textarea.value.slice(end);
        textarea.value = before + text + after;
        const pos = start + text.length;
        textarea.focus();
        textarea.setSelectionRange(pos, pos);
    }

    document.querySelectorAll('[data-placeholder-badges]').forEach(function (wrap) {
        const field = wrap.closest('.standard-text-field');
        const textarea = field?.querySelector('textarea');
        if (!textarea) return;
        wrap.querySelectorAll('.placeholder-badge').forEach(function (badge) {
            badge.addEventListener('click', function () {
                insertAtCursor(textarea, badge.dataset.placeholder || '');
            });
        });
    });

    document.querySelectorAll('[data-text-key]').forEach(function (field) {
        const key = field.dataset.textKey;
        const textarea = field.querySelector('[data-standard-textarea]');
        const saveBtn = field.querySelector('[data-save-text]');
        const feedback = field.querySelector('[data-field-feedback]');
        if (!key || !textarea || !saveBtn) return;

        saveBtn.addEventListener('click', async function () {
            saveBtn.disabled = true;
            setFeedback(feedback, 'Сохранение…', false);
            try {
                const response = await fetch('/misc/texts/' + encodeURIComponent(key), {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf,
                    },
                    body: JSON.stringify({ body: textarea.value }),
                });
                const data = await response.json();
                if (!response.ok || !data.success) {
                    const msg = (data.messages && data.messages[0]) || 'Не удалось сохранить';
                    setFeedback(feedback, msg, true);
                    return;
                }
                textarea.value = data.body ?? textarea.value;
                setFeedback(feedback, (data.messages && data.messages[0]) || 'Сохранено', false);
            } catch (e) {
                setFeedback(feedback, 'Ошибка сети', true);
            } finally {
                saveBtn.disabled = false;
            }
        });
    });

    const commentEditor = document.querySelector('[data-comment-editor]');
    const commentTextarea = commentEditor?.querySelector('[data-comment-textarea]');
    const commentSaveBtn = commentEditor?.querySelector('[data-save-comment]');
    const commentFeedback = commentEditor?.querySelector('[data-comment-feedback]');
    const editingIdInput = commentEditor?.querySelector('[data-editing-comment-id]');
    const list = document.getElementById('standard-comments-list');

    function clearEmptyPlaceholder() {
        list?.querySelector('[data-comments-empty]')?.remove();
    }

    function renderCommentItem(comment) {
        const li = document.createElement('li');
        li.className = 'flex items-start gap-3 px-4 py-3 bg-white';
        li.dataset.commentId = String(comment.id);
        li.innerHTML =
            '<p class="flex-1 text-sm whitespace-pre-wrap break-words" data-comment-body></p>' +
            '<div class="flex gap-1 shrink-0">' +
            '<button type="button" class="p-1.5 rounded-full text-gray-500 hover:bg-gray-100 hover:text-blue-600" title="Редактировать" data-edit-comment aria-label="Редактировать">' +
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4"><path d="m2.695 14.762-1.262 3.155a.5.5 0 0 0 .65.65l3.155-1.262a4 4 0 0 0 1.343-.886L17.5 5.5a2.121 2.121 0 0 0-3-3L3.58 13.42a4 4 0 0 0-.885 1.343Z" /></svg>' +
            '</button>' +
            '<button type="button" class="p-1.5 rounded-full text-gray-500 hover:bg-red-50 hover:text-red-600" title="Удалить" data-delete-comment aria-label="Удалить">' +
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" class="w-4 h-4"><path d="M6.28 5.22a.75.75 0 0 0-1.06 1.06L8.94 10l-3.72 3.72a.75.75 0 1 0 1.06 1.06L10 11.06l3.72 3.72a.75.75 0 1 0 1.06-1.06L11.06 10l3.72-3.72a.75.75 0 0 0-1.06-1.06L10 8.94 6.28 5.22Z" /></svg>' +
            '</button>' +
            '</div>';
        li.querySelector('[data-comment-body]').textContent = comment.body;
        return li;
    }

    function resetCommentEditor() {
        if (commentTextarea) commentTextarea.value = '';
        if (editingIdInput) editingIdInput.value = '';
    }

    commentSaveBtn?.addEventListener('click', async function () {
        const body = (commentTextarea?.value || '').trim();
        if (!body) {
            setFeedback(commentFeedback, 'Введите текст комментария', true);
            return;
        }

        const editingId = editingIdInput?.value || '';
        const url = editingId ? '/misc/comments/' + editingId : '/misc/comments';
        const method = editingId ? 'PUT' : 'POST';

        commentSaveBtn.disabled = true;
        setFeedback(commentFeedback, 'Сохранение…', false);

        try {
            const response = await fetch(url, {
                method: method,
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ body: body }),
            });
            const data = await response.json();
            if (!response.ok || !data.success) {
                const msg = (data.messages && data.messages[0])
                    || (data.errors && data.errors.body && data.errors.body[0])
                    || 'Не удалось сохранить';
                setFeedback(commentFeedback, msg, true);
                return;
            }

            clearEmptyPlaceholder();
            if (editingId) {
                const row = list?.querySelector('[data-comment-id="' + editingId + '"]');
                const bodyEl = row?.querySelector('[data-comment-body]');
                if (bodyEl) bodyEl.textContent = data.comment.body;
            } else if (list && data.comment) {
                list.prepend(renderCommentItem(data.comment));
            }

            resetCommentEditor();
            setFeedback(commentFeedback, (data.messages && data.messages[0]) || 'Сохранено', false);
        } catch (e) {
            setFeedback(commentFeedback, 'Ошибка сети', true);
        } finally {
            commentSaveBtn.disabled = false;
        }
    });

    list?.addEventListener('click', async function (event) {
        const editBtn = event.target.closest('[data-edit-comment]');
        const deleteBtn = event.target.closest('[data-delete-comment]');
        const row = event.target.closest('[data-comment-id]');
        if (!row) return;
        const id = row.dataset.commentId;

        if (editBtn) {
            const body = row.querySelector('[data-comment-body]')?.textContent || '';
            if (commentTextarea) commentTextarea.value = body;
            if (editingIdInput) editingIdInput.value = id;
            commentTextarea?.focus();
            setFeedback(commentFeedback, 'Редактирование комментария #' + id, false);
            return;
        }

        if (deleteBtn) {
            if (!confirm('Удалить комментарий?')) return;
            try {
                const response = await fetch('/misc/comments/' + id, {
                    method: 'DELETE',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-CSRF-TOKEN': csrf,
                    },
                });
                const data = await response.json();
                if (!response.ok || !data.success) {
                    alert((data.messages && data.messages[0]) || 'Не удалось удалить');
                    return;
                }
                row.remove();
                if (editingIdInput?.value === id) {
                    resetCommentEditor();
                }
                if (list && !list.querySelector('[data-comment-id]')) {
                    const empty = document.createElement('li');
                    empty.className = 'px-4 py-6 text-sm text-gray-500 text-center';
                    empty.dataset.commentsEmpty = '1';
                    empty.textContent = 'Пока нет комментариев';
                    list.appendChild(empty);
                }
            } catch (e) {
                alert('Ошибка сети');
            }
        }
    });
});
</script>
@endpush

@endif
