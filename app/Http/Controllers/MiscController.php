<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\City;
use App\Enums\PostingChannel;
use App\Enums\StandardTextKey;
use App\Http\Requests\StoreStandardCommentRequest;
use App\Http\Requests\UpdateStandardCommentRequest;
use App\Http\Requests\UpdateStandardTextRequest;
use App\Models\StandardComment;
use App\Services\Posting\ChannelGroupDirectory;
use App\Services\StandardCommentService;
use App\Services\StandardTextRenderer;
use App\Services\StandardTextService;
use App\Services\Vk\Video\VkVideoSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

class MiscController extends Controller
{
    public function index(
        Request $request,
        ChannelGroupDirectory $groups,
        StandardTextService $texts,
        StandardCommentService $comments,
        VkVideoSettings $videoSettings,
    ): View {
        $allGroups = $groups->all();
        $editing = $request->integer('edit');

        return view('misc', [
            'videoSettings' => $videoSettings->get(),
            'groups' => $allGroups->groupBy('channel'),
            'editingGroup' => $editing ? $allGroups->firstWhere('id', $editing) : null,
            'groupChannels' => PostingChannel::cases(),
            'cities' => City::cases(),
            'texts' => $texts->allBodiesByKey(),
            'comments' => $comments->allOrdered(),
            'placeholders' => StandardTextRenderer::placeholders(),
            'commentPlaceholders' => StandardTextRenderer::placeholders(forComment: true),
            'keys' => [
                'birthday_male' => StandardTextKey::BirthdayWishMale->value,
                'birthday_female' => StandardTextKey::BirthdayWishFemale->value,
                'birthday_discount' => StandardTextKey::BirthdayDiscount->value,
                'welcome' => StandardTextKey::FriendRequestWelcome->value,
            ],
        ]);
    }

    public function updateVideo(Request $request, VkVideoSettings $settings): RedirectResponse
    {
        $request->validateWithBag('video', [
            'upload_enabled' => ['required', 'boolean'],
            'delete_on_archive' => ['required', 'boolean'],
        ]);
        $settings->save(
            $request->boolean('upload_enabled'),
            $request->boolean('delete_on_archive'),
        );

        return redirect()->route('misc', ['tab' => 'video'])->with('video_saved', 'Настройки видео сохранены.');
    }

    public function updateText(
        UpdateStandardTextRequest $request,
        string $key,
        StandardTextService $texts,
    ): JsonResponse {
        $enum = StandardTextKey::tryFrom($key);
        if ($enum === null) {
            return response()->json([
                'success' => false,
                'messages' => ['Неизвестный тип текста'],
            ], 422);
        }

        $body = (string) ($request->input('body') ?? '');
        $saved = $texts->upsert($enum, $body);

        Log::channel('job')->info('APP: Стандартный текст обновлён', [
            'key' => $enum->value,
        ]);

        return response()->json([
            'success' => true,
            'messages' => ['Сохранено'],
            'key' => $saved->key->value,
            'body' => (string) ($saved->body ?? ''),
        ]);
    }

    public function storeComment(
        StoreStandardCommentRequest $request,
        StandardCommentService $comments,
    ): JsonResponse {
        $body = trim((string) $request->input('body'));
        $comment = $comments->create($body);

        Log::channel('job')->info('APP: Стандартный комментарий создан', [
            'comment_id' => $comment->id,
        ]);

        return response()->json([
            'success' => true,
            'messages' => ['Комментарий добавлен'],
            'comment' => [
                'id' => $comment->id,
                'body' => $comment->body,
            ],
        ]);
    }

    public function updateComment(
        UpdateStandardCommentRequest $request,
        int $id,
        StandardCommentService $comments,
    ): JsonResponse {
        $comment = StandardComment::query()->findOrFail($id);
        $body = trim((string) $request->input('body'));
        $updated = $comments->update($comment, $body);

        Log::channel('job')->info('APP: Стандартный комментарий обновлён', [
            'comment_id' => $updated->id,
        ]);

        return response()->json([
            'success' => true,
            'messages' => ['Комментарий сохранён'],
            'comment' => [
                'id' => $updated->id,
                'body' => $updated->body,
            ],
        ]);
    }

    public function destroyComment(
        int $id,
        StandardCommentService $comments,
    ): JsonResponse {
        $comment = StandardComment::query()->findOrFail($id);
        $comments->delete($comment);

        Log::channel('job')->info('APP: Стандартный комментарий удалён', [
            'comment_id' => $id,
        ]);

        return response()->json([
            'success' => true,
            'messages' => ['Комментарий удалён'],
            'id' => $id,
        ]);
    }
}
