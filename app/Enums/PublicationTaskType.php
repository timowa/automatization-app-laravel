<?php

declare(strict_types=1);

namespace App\Enums;

enum PublicationTaskType: string
{
    case VK_UPLOAD_IMAGES = 'vk_upload_images';
    case VK_POST = 'vk_post';
    case VK_CHECK_VIDEOS = 'vk_check_videos';
    case VK_UPLOAD_VIDEO = 'vk_upload_video';
    case VK_LIKE = 'vk_like';
    case VK_COMMENT = 'vk_comment';
    case VK_STORY = 'vk_story';
    case VK_LOOP_STORY = 'vk_loop_story';
    case VK_END_LOOP_STORY = 'vk_end_loop_story';
    case VK_REPOST = 'vk_repost';
    case VK_CREATE_PRODUCT = 'vk_create_product';
    case VK_EDIT_PRODUCT = 'vk_edit_product';
    case VK_DELETE_ARCHIVE_VIDEO = 'vk_delete_archive_video';
    case VK_ARCHIVE_PRODUCT = 'vk_archive_product';

    case OK_POST = 'ok_post';
    case OK_CHECK_VIDEOS = 'ok_check_videos';
    case OK_UPLOAD_VIDEO = 'ok_upload_video';
    case OK_MOMENT = 'ok_moment';
    case OK_REPOST = 'ok_repost';
    case OK_PRODUCT = 'ok_product';
    case OK_CLOSE_PRODUCT = 'ok_close_product';
    case CHANNEL_ACTION = 'channel_action';

    public function checksVideos(): bool
    {
        return in_array($this, [self::VK_CHECK_VIDEOS, self::OK_CHECK_VIDEOS], true);
    }

    public function uploadsVideo(): bool
    {
        return in_array($this, [self::VK_UPLOAD_VIDEO, self::OK_UPLOAD_VIDEO], true);
    }

    public function logChannel(): string
    {
        return match ($this) {
            self::VK_UPLOAD_IMAGES => 'vk-images',
            self::VK_DELETE_ARCHIVE_VIDEO, self::VK_CHECK_VIDEOS, self::VK_UPLOAD_VIDEO => 'vk-videos',
            self::OK_CHECK_VIDEOS, self::OK_UPLOAD_VIDEO => 'ok-videos',
            self::VK_POST => 'vk',
            self::VK_LIKE => 'vk-likes',
            self::VK_COMMENT => 'vk-comments',
            self::VK_STORY, self::VK_LOOP_STORY, self::VK_END_LOOP_STORY => 'vk-stories',
            self::VK_REPOST => 'vk-reposts',
            self::VK_CREATE_PRODUCT, self::VK_EDIT_PRODUCT, self::VK_ARCHIVE_PRODUCT => 'vk-products',
            self::OK_POST => 'ok',
            self::OK_MOMENT => 'ok-stories',
            self::OK_REPOST => 'ok-reposts',
            self::OK_PRODUCT, self::OK_CLOSE_PRODUCT => 'ok-products',
            self::CHANNEL_ACTION => 'posting',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::OK_POST => 'Публикация поста',
            self::VK_CHECK_VIDEOS, self::OK_CHECK_VIDEOS => 'Проверка видео объекта',
            self::VK_UPLOAD_VIDEO, self::OK_UPLOAD_VIDEO => 'Загрузка видео',
            self::OK_MOMENT => 'Момент со ссылкой на пост',
            self::OK_REPOST => 'Репост',
            self::OK_PRODUCT => 'Создание или обновление товара',
            self::OK_CLOSE_PRODUCT => 'Закрытие товара',
            self::CHANNEL_ACTION => 'Публикация',

            self::VK_UPLOAD_IMAGES => 'Загрузка фото',
            self::VK_DELETE_ARCHIVE_VIDEO => 'Удаление видео ВКонтакте',
            self::VK_POST => 'Публикация поста',
            self::VK_LIKE => 'Лайк поста',
            self::VK_COMMENT => 'Комментарий',
            self::VK_STORY => 'Публикация истории',
            self::VK_LOOP_STORY => 'Циклическая история',
            self::VK_END_LOOP_STORY => 'Остановка циклической истории',
            self::VK_REPOST => 'Репост',
            self::VK_CREATE_PRODUCT => 'Создание товара',
            self::VK_EDIT_PRODUCT => 'Редактирование товара',
            self::VK_ARCHIVE_PRODUCT => 'Архивация товара',
        };
    }
}
