<?php

namespace App\Helpers;

use App\Enums\PublicationTaskType;
use App\Jobs\ArchiveVkProductJob;
use App\Jobs\CheckPublicationVideosJob;
use App\Jobs\UploadPublicationVideoJob;
use App\Jobs\CloseOkProductJob;
use App\Jobs\CreateOkMomentJob;
use App\Jobs\CreateOkPostJob;
use App\Jobs\CreateOkRepostJob;
use App\Jobs\CreateVkCommentJob;
use App\Jobs\CreateVkLikeJob;
use App\Jobs\CreateVkLoopStoryJob;
use App\Jobs\CreateVkPostJob;
use App\Jobs\CreateVkProductJob;
use App\Jobs\CreateVkRepostJob;
use App\Jobs\CreateVkStoriesJob;
use App\Jobs\DeleteVideosFromArchivePost;
use App\Jobs\EditVkProductJob;
use App\Jobs\EndVkLoopStoryJob;
use App\Jobs\ExecuteChannelTaskJob;
use App\Jobs\PublishOkProductJob;
use App\Jobs\UploadVkImagesJob;

final class JobResolver
{
    public function resolve(PublicationTaskType $type): string
    {
        return match ($type) {
            PublicationTaskType::VK_CHECK_VIDEOS, PublicationTaskType::OK_CHECK_VIDEOS => CheckPublicationVideosJob::class,
            PublicationTaskType::VK_UPLOAD_VIDEO, PublicationTaskType::OK_UPLOAD_VIDEO => UploadPublicationVideoJob::class,
            PublicationTaskType::OK_POST => CreateOkPostJob::class,
            PublicationTaskType::OK_MOMENT => CreateOkMomentJob::class,
            PublicationTaskType::OK_REPOST => CreateOkRepostJob::class,
            PublicationTaskType::OK_PRODUCT => PublishOkProductJob::class,
            PublicationTaskType::OK_CLOSE_PRODUCT => CloseOkProductJob::class,
            PublicationTaskType::CHANNEL_ACTION => ExecuteChannelTaskJob::class,
            PublicationTaskType::VK_DELETE_ARCHIVE_VIDEO => DeleteVideosFromArchivePost::class,
            PublicationTaskType::VK_UPLOAD_IMAGES => UploadVkImagesJob::class,
            PublicationTaskType::VK_POST => CreateVkPostJob::class,
            PublicationTaskType::VK_STORY => CreateVkStoriesJob::class,
            PublicationTaskType::VK_REPOST => CreateVkRepostJob::class,
            PublicationTaskType::VK_COMMENT => CreateVkCommentJob::class,
            PublicationTaskType::VK_LIKE => CreateVkLikeJob::class,
            PublicationTaskType::VK_LOOP_STORY => CreateVkLoopStoryJob::class,
            PublicationTaskType::VK_END_LOOP_STORY => EndVkLoopStoryJob::class,
            PublicationTaskType::VK_CREATE_PRODUCT => CreateVkProductJob::class,
            PublicationTaskType::VK_EDIT_PRODUCT => EditVkProductJob::class,
            PublicationTaskType::VK_ARCHIVE_PRODUCT => ArchiveVkProductJob::class,
        };
    }
}
