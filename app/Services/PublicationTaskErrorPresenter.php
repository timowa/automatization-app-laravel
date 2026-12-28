<?php

declare(strict_types=1);

namespace App\Services;

use App\Logging\SensitiveDataRedactor;

final class PublicationTaskErrorPresenter
{
    public const OK_GROUP_RESHARE_DENIED = 'У агента нет прав на репост в эту группу Одноклассников.';

    public const OK_GROUP_PRODUCT_DENIED = 'Одноклассники запретили создание товара в этой группе. Проверьте права агента и настройки группы.';

    public const OK_GROUP_PRODUCT_ERROR = 'errors.group.cannot_create_advert';

    public const OK_RATE_LIMIT = 'Одноклассники ограничили частоту отправки. Повторите попытку позже.';

    public const OK_GROUP_RESHARE_ERROR = 'errors.group.cannot_create_suggested_topic';

    public function present(?string $error): string
    {
        if ($error === null || trim($error) === '') {
            return 'Причина сбоя не указана. Обратитесь к администратору.';
        }

        $error = (new SensitiveDataRedactor)->redactString($error);
        $normalized = mb_strtolower($error);

        $videoError = match ($normalized) {
            'reserved_file_missing', 'ready_file_missing' => 'Подготовленный файл видео недоступен.',
            'upload_host_not_trusted' => 'Домен загрузки видео был отклонён.',
            'host_forbidden' => 'Домен исходной ссылки на видео не разрешён.',
            'address_forbidden', 'redirect_forbidden', 'peer_mismatch' => 'Адрес передачи видео отклонён.',
            'source_unavailable' => 'Не удалось скачать видео по исходной ссылке.',
            'dns_unavailable' => 'Сервер видео недоступен.',
            'video_too_large' => 'Файл видео превышает допустимый размер.',
            'unsupported_video_content' => 'Формат видео не поддерживается.',
            'storage_limit' => 'Недостаточно места для видео.',
            'storage_unavailable', 'storage_write_failed', 'file_commit_failed', 'invalid_file_key' => 'Не удалось сохранить файл видео.',
            'video_permission_missing', 'vk_access_denied' => 'У агента нет доступа к загрузке видео ВК.',
            'assignment_or_access_changed', 'assignment_or_source_changed', 'vk_owner_unconfirmed' => 'Изменились данные объекта или аккаунта агента.',
            'upload_paused' => 'Загрузка видео выключена.',
            'vk_rate_limit' => 'ВКонтакте ограничил частоту запросов.',
            'reservation_unconfirmed', 'reservation_outcome_unknown' => 'ВКонтакте не подтвердил создание видео.',
            'ok_video_reservation_unconfirmed' => 'Одноклассники не подтвердили создание видео.',
            'ok_video_requires_review' => 'Нужно проверить предыдущую загрузку в Одноклассниках.',
            'ok_video_api_rejected' => 'Одноклассники отклонили загрузку видео.',
            'transfer_not_started', 'transfer_attempts_exhausted' => 'Не удалось отправить файл видео.',
            'transfer_response_missing', 'transfer_response_invalid', 'transfer_receipt_unconfirmed',
            'video_confirmation_timeout', 'ok_video_transfer_unconfirmed' => 'Площадка не подтвердила загрузку видео.',
            'privacy_unconfirmed' => 'ВКонтакте не подтвердил видимость видео.',
            'invalid_phase', 'lease_lost', 'video_upload_stopped' => 'Обработка видео прервалась.',
            'video_upload_failed', 'operation_failed' => 'Не удалось загрузить видео.',
            default => null,
        };
        if ($videoError !== null) {
            return $videoError;
        }

        return match (true) {
            str_contains($normalized, self::OK_GROUP_PRODUCT_ERROR) => self::OK_GROUP_PRODUCT_DENIED,
            str_contains($normalized, self::OK_GROUP_RESHARE_ERROR) => self::OK_GROUP_RESHARE_DENIED,
            str_contains($normalized, 'flood control') => 'ВКонтакте ограничил частоту отправки. Повторите попытку позже.',
            str_contains($normalized, 'не найдено групп, в которые пользователь имеет право постить'),
            str_contains($normalized, 'нет групп, в которые пользователь имеет право') => 'У агента нет прав на публикацию в настроенных группах ВКонтакте.',
            str_contains($normalized, 'для агента не задан токен') => 'Агенту нужно подключить ВКонтакте для публикации.',
            str_contains($normalized, 'пост удалён'),
            str_contains($normalized, 'пост удален'),
            str_contains($normalized, 'пост не найден') => 'пост удалён или не найден',
            str_contains($normalized, 'оффер не найден'),
            str_contains($normalized, 'оффер для поста не найден') => 'Объект недвижимости не найден.',
            str_contains($normalized, 'нет стандартных текстов комментариев') => 'нет стандартных текстов комментариев',
            str_contains($normalized, 'captcha') => 'ВКонтакте запросил проверку «Я не робот». Агенту нужно пройти её.',
            str_contains($normalized, 'выполнение задачи прервано (таймаут или остановка воркера)'),
            str_contains($normalized, 'has timed out'),
            str_contains($normalized, 'attempted too many times') => 'Выполнение задачи прервалось. Проверьте результат публикации.',
            str_contains($normalized, 'вконтакте не сохранил историю (count = 0)') => 'ВКонтакте не сохранил историю.',
            default => $this->shorten($error),
        };
    }

    private function shorten(string $error): string
    {
        $error = trim($error);
        if (mb_strlen($error) <= 120) {
            return $error;
        }

        return mb_substr($error, 0, 117).'…';
    }
}
